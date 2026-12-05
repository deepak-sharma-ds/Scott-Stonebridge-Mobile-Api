# Campaign Email Automation — Manual Testing & Client Demo Guide

> **SUPERSEDED (2026-10):** the delayed-job / status-dropdown behaviour described below was replaced by a dispatcher + claim model. See `Email-Automation-Lifecycle-and-Deployment.md` for the current lifecycle, webhook inbox and deployment steps.

This is a step-by-step walkthrough for manually exercising the whole Campaign
Email Automation feature end-to-end on a local/staging environment, without
needing a real Shopify store event or a real Klaviyo send. Use it to rehearse
a client demo or to sanity-check the feature after a deploy.

Code referenced below: [config/campaign_email.php](../config/campaign_email.php), [routes/webhook.php](../routes/webhook.php), [routes/admin.php](../routes/admin.php), [CampaignPaidWebhookController.php](../app/Http/Controllers/Webhook/Campaign/CampaignPaidWebhookController.php), [CampaignOrderUpdatedWebhookController.php](../app/Http/Controllers/Webhook/Campaign/CampaignOrderUpdatedWebhookController.php), [CampaignOrderCancelledWebhookController.php](../app/Http/Controllers/Webhook/Campaign/CampaignOrderCancelledWebhookController.php), [MarketingCampaignController.php](../app/Http/Controllers/Admin/MarketingCampaignController.php), [CampaignProductController.php](../app/Http/Controllers/Admin/CampaignProductController.php), [CampaignLinkGenerator.php](../app/Services/CampaignEmail/CampaignLinkGenerator.php).

---

## Part 1 — How the pieces fit together

```
Admin (you)                     Klaviyo                    Shopify                  This app
────────────                    ───────                    ───────                  ─────────
1. Create campaign
2. Link product(s)
3. Generate AI response  ───────────────────────────────────────────────────────▶  campaign_product_responses
4. Copy cart permalink   ──▶  paste into email  ──▶  customer clicks  ──▶  cart
                                                                         has _campaign_key
                                                                         property
                                                        checkout ──▶  orders/paid webhook
                                                                              │
                                                                              ▼
                                                              CampaignPaidWebhookController
                                                              → resolves campaign_key → product
                                                              → creates campaign_deliveries row
                                                              → schedules SendCampaignEmailJob

                                            (optional) customer later buys
                                            same-day upgrade on that order
                                                        │
                                                        ▼
                                              orders/updated webhook
                                              → CampaignOrderUpdatedWebhookController
                                              → pulls the send time forward

                                            (optional) order cancelled / refunded
                                                        │
                                                        ▼
                                              orders/cancelled or refunds/create webhook
                                              → CampaignOrderCancelledWebhookController
                                              → marks unsent delivery(ies) cancelled

                                                                        queue:work processes
                                                                        SendCampaignEmailJob
                                                                        → sends email, fulfills line item
```

Two things worth telling the client up front:

- **Klaviyo only builds/sends the marketing email itself.** This app never
  talks to the Klaviyo API for this feature — it only reacts to the Shopify
  order that results from a customer clicking the link inside that email.
- **The AI response is written once, ahead of time**, when you click
  "Generate" in the admin screen — not live at purchase time. The webhook
  just looks up the already-generated text and queues it for sending.

---

## Part 2 — One-time local setup

### 2.1 Confirm HMAC verification is off for local testing

Shopify normally signs every webhook with `X-Shopify-Hmac-Sha256`, which this
app can verify. For local demos you don't have a real Shopify signature to
send, so confirm it's disabled in `.env`:

```
SHOPIFY_WEBHOOK_HMAC_ENABLED=false
```

This is already the default in this repo's `.env`. With it `false`, the
`shopify.hmac` middleware lets every request through unsigned — fine for a
local/staging demo, but **do not ship this to a real production Shopify
integration** without turning it back on and configuring `SHOPIFY_WEBHOOK_SECRET`.

### 2.2 Start a queue worker

Campaign emails are queued, not sent synchronously. Every job this feature
dispatches (`SendCampaignEmailJob`, `NotifyCampaignFailureJob`,
`MarkCampaignOrderFulfilledJob`) runs on the `campaign-emails-mail` queue:

```bash
php artisan queue:work --queue=campaign-emails-mail --tries=1
```

Leave this running in its own terminal for the whole demo. Without it,
deliveries will sit at `status = pending`/`generated` forever.

### 2.3 Point mail somewhere you can see it

`.env` currently has `MAIL_MAILER=smtp` pointed at a real mailbox. For a demo
where you want to *see* the rendered email without risking a real send,
temporarily switch to the log driver:

```
MAIL_MAILER=log
```

Then tail the log while the queue worker runs:

```bash
php artisan pail
```

(or `tail -f storage/logs/laravel.log`). Switch `MAIL_MAILER` back to `smtp`
afterwards if you want the client to actually receive the demo email in
their inbox instead.

### 2.4 Have an admin-authenticated browser session

The registry screens in Part 3 sit behind `auth` middleware
(`routes/admin.php`) — log into the admin panel as you normally would before
continuing.

---

## Part 3 — Admin registry walkthrough (what you demo live)

### 3.1 Create a campaign

1. Go to **Admin → Marketing Campaigns → Create** (`/admin/marketing-campaigns/create`).
2. Fill in:
   - **Name**: e.g. `Spring Sale 2026`
   - **Campaign key**: leave blank — it auto-slugifies from the name (e.g. `spring-sale-2026`). This is the value that ends up in the Shopify cart property, so keep it if you want a specific one.
   - **Klaviyo campaign ID**: optional, purely a cross-reference label — paste the Klaviyo campaign ID here if you already built it there, or leave blank for the demo.
   - **Status**: set to **Active**. Only `active` campaigns are honored when an order comes in — `draft` is the safe default while you're still linking products so nothing attributes prematurely.
3. Save. You land on the campaign's **show** page — this is your hub for everything else below.

### 3.2 Link a product to the campaign

On the campaign's show page, use the "Link a product" form:

- **Shopify product ID** — the numeric product ID from Shopify admin (Product → URL or "More actions → Edit product" shows it), *not* the handle.
- **Shopify variant ID** — the numeric variant ID (needed to build the cart permalink below — a product with no variant ID here can't generate a link).
- **Product title** — optional, display-only label so you can tell products apart in this list.
- **Email subject** — optional override for the email subject line; falls back to a generic subject if left blank.
- **Prompt template** — optional. Leave blank to use the feature's default system prompt, or write a custom instruction (can reference `$productTitle`/`$campaignName`) if you want the AI response tailored to this specific product.

Submit — the product now appears in the campaign's linked-products table.

### 3.3 Generate the AI email response

Next to the linked product, click **Generate**. This calls OpenAI once and
stores the result in `campaign_product_responses` — this is the exact text
that will go out in the email later; nothing is generated at purchase time.

- Click **Regenerate** any time to overwrite it with a fresh AI response (useful if you want to demo a content tweak).
- If this step is skipped, an order attributed to this product will still create a `campaign_deliveries` row, but it lands in `status = failed` with `error_message` explaining no response exists yet — a good failure-path demo (see Part 5).

### 3.4 Copy the cart permalink

Once the product has a variant ID, a read-only link + **Copy** button appears
next to it. This is the exact URL you'd paste into the Klaviyo email's button
— it's a normal Shopify `/cart/{variant}:{qty}` permalink with a hidden
`_campaign_key` cart property baked into the `properties` query param. This
one URL is the entire attribution mechanism — no Klaviyo API call, no extra
tracking pixel, nothing else needed.

Copy it now; you'll open it in a browser (or replay it via curl in Part 4) to
simulate the customer clicking the email link.

---

## Part 4 — Simulating the customer journey (webhooks)

Real Shopify webhooks are HTTP POSTs to your app with a JSON body. Since HMAC
is disabled locally (2.1), you can replay these with `curl` directly — no
Shopify store required for the demo. Replace `<host>` with your local app URL
(e.g. `http://scott-stonebridge-mobile-api.test`) and swap the IDs for real
values from your linked product.

### 4.1 Simulate the cart property actually being carried through

Optional but convincing for a client demo: open the copied cart permalink in
a browser, add the item, and go to checkout — Shopify's checkout carries the
`_campaign_key` line-item property all the way to the real order. You can
stop before paying if using a real store; the point demonstrated is the
property surviving into the cart.

### 4.2 Simulate `orders/paid` — the purchase attribution

```bash
curl -X POST http://<host>/webhook/order-paid-campaign \
  -H "Content-Type: application/json" \
  -H "X-Shopify-Topic: orders/paid" \
  -H "X-Shopify-Webhook-Id: demo-paid-001" \
  -d '{
    "order": {
      "id": 900001,
      "email": "demo.customer@example.com",
      "customer": {"first_name": "Demo", "last_name": "Customer"},
      "line_items": [
        {
          "id": 700001,
          "product_id": <shopify_product_id from 3.2>,
          "properties": [
            {"name": "_campaign_key", "value": "<campaign_key from 3.1>"}
          ]
        }
      ]
    }
  }'
```

Expected: `200 OK`. Check the result:

```bash
php artisan tinker --execute '
$d = App\Models\CampaignDelivery::latest()->first();
echo $d->status . " | scheduled_at=" . $d->scheduled_at . " | order=" . $d->shopify_order_id;
'
```

- `status` should be `pending` for a resolved line (it stays `pending` right up until the queue actually sends it in 4.5). A line that cannot be resolved is created as `needs_review` instead (see below and Part 6).
- `scheduled_at` should be a few days out — the normal (non-expedited) 3–7 day window from `campaign_email.schedule.*`.
- One delivery is created **per unit**: add `"quantity": 3` to the line item and you get three rows (`unit` 1, 2, 3). Only unit 1 is `pending`; units 2 and 3 are `needs_review` with the reason "Repeat purchase" (Part 6).
- If you skipped Part 3.3 (no AI response yet), `status` will be `needs_review` with `review_reason = response_missing` ("Response body not found…") — a good moment to show the client the fail-safe: the order isn't blocked, the admin gets one digest email per order via `SendCampaignReviewEntryDigestJob`, and nothing is sent or retried until an admin acts.

**Isolation check** — repeat the same request with `_campaign_key` value
omitted or set to a bogus key. Confirm it still returns `200` and creates a
`needs_review` delivery (reason `campaign_key_missing` / `campaign_key_unknown`)
rather than erroring — the webhook never lets a bad attribution 500 or block
the Shopify order. The customer is never emailed for a held delivery.

### 4.3 Simulate `orders/updated` — same-day shipping upgrade

To demo the expedite path, replay the *same* order id with a shipping line
whose title matches `campaign_email.expedite.shipping_titles`
(default: `SAME DAY GUARANTEE - Via Email`):

```bash
curl -X POST http://<host>/webhook/order-updated-campaign \
  -H "Content-Type: application/json" \
  -H "X-Shopify-Topic: orders/updated" \
  -H "X-Shopify-Webhook-Id: demo-updated-001" \
  -d '{
    "order": {
      "id": 900001,
      "shipping_lines": [
        {"title": "SAME DAY GUARANTEE - Via Email", "is_removed": false}
      ]
    }
  }'
```

Re-run the tinker check from 4.2 — `scheduled_at` should now be within the
next 1–24 hours (`campaign_email.expedite.min_hours`/`max_hours`), and
`expedited_at` should be set. The original job dispatched in 4.2 is still
queued and harmless: whichever of the two jobs runs first sends the email,
the other sees `status = sent` and no-ops (no double-send).

**Isolation check** — a delivery already at `status = sent` (see 4.5) is
untouched by replaying this request; and an order with no matching
`campaign_deliveries` row at all (e.g. `order.id: 900099`) returns
`{"message": "Nothing to expedite"}` without error.

### 4.4 Simulate cancellation / refund

**Full cancellation** — stops every unsent delivery on the order, including entries held in Needs Review (the internal Shopify order tag is then removed):

```bash
curl -X POST http://<host>/webhook/order-cancelled-campaign \
  -H "Content-Type: application/json" \
  -H "X-Shopify-Topic: orders/cancelled" \
  -H "X-Shopify-Webhook-Id: demo-cancel-001" \
  -d '{"order": {"id": 900001}}'
```

**Partial refund** — acts per unit of the refunded line item. Extra units
(Repeat Purchase entries, held or pending) are cancelled first, highest unit
number first; unit 1 is cancelled only when the whole line is refunded.
`quantity` is the number of units refunded (default 1). Use a fresh order id
with a quantity-3 line to see it clearly:

```bash
curl -X POST http://<host>/webhook/order-cancelled-campaign \
  -H "Content-Type: application/json" \
  -H "X-Shopify-Topic: refunds/create" \
  -H "X-Shopify-Webhook-Id: demo-refund-001" \
  -d '{
    "refund": {
      "order_id": 900001,
      "refund_line_items": [
        {"line_item_id": 700001, "quantity": 1}
      ]
    }
  }'
```

Confirm via tinker: with quantity 3 and 1 unit refunded, unit 3 is
`cancelled`, unit 2 stays `needs_review` and unit 1 is untouched. Refunding 2
cancels units 3 and 2; refunding 3 cancels all three. The remaining held units
show a "Partly refunded" note in the admin and carry `line_refunded_quantity`.
A refund that arrives before `orders/paid` was processed is retried by the
webhook inbox until the deliveries exist (it is never lost). Deliveries of
other line items on the same order are untouched.

### 4.5 Let the queue actually send it

With the queue worker from 2.2 running, force a delivery to send immediately
instead of waiting for its scheduled time:

```bash
php artisan tinker --execute '
App\Models\CampaignDelivery::latest()->first()->update(["scheduled_at" => now()->subMinute()]);
App\Jobs\Campaign\SendCampaignEmailJob::dispatchSync(App\Models\CampaignDelivery::latest()->first()->id);
'
```

Check the log (2.3) for the rendered email, and confirm the delivery is now
`status = sent` with `sent_at` set, and (if `campaign_email.fulfillment.enabled`
is true) `fulfilled_at` set shortly after via `MarkCampaignOrderFulfilledJob`.

### 4.6 Check delivery proof and open tracking

After 4.5, open the delivery in the admin (Campaign Deliveries → View) and check the
**Delivery & Legal Audit Trail** card: with a log/array mailer the status reads
`Pending / Sent` and the SMTP response shows `transport:<mailer>`; with real Google SMTP it
reads `Delivered (250 OK)` with the Message-ID. To simulate an open, fetch the pixel URL from the
rendered email (`/track/email/{tracking_token}`): the card shows `Opened (Direct)` with a count
of 1 (repeat fetches within 5 seconds are ignored). Use the **Engagement** filter on the list to
find it, and re-send the delivery to see the earlier send under **Send History**. "Send Test to
Me" emails never record anything.

---

## Part 5 — Fail-safe / isolation checklist

Run through these quickly before a client demo to have the "what if it goes
wrong" answers ready:

| Scenario | Expected result |
|---|---|
| `_campaign_key` missing from line item properties | `campaign_deliveries` row created with `status = needs_review` (`campaign_key_missing`), order not blocked, admin digest sent, customer never emailed |
| `_campaign_key` doesn't match any campaign | Same — `needs_review` (`campaign_key_unknown`), specific message |
| Campaign exists but `status != active` (e.g. `draft`) at order time | Same — `needs_review` (`campaign_inactive`) |
| Product linked but no response generated yet (3.3 skipped) | Same — `needs_review` (`response_missing`) |
| Vip product not linked to the campaign in the key | Same — `needs_review` (`product_not_linked`) |
| Product not vip-tagged, or also a Reading Product | Same — `needs_review` (`not_vip_product` / `ambiguous_product`) |
| Order has no customer email | Same — `needs_review` (`customer_email_missing`) |
| Same customer buys the same campaign product again (quantity > 1, second line or later order) | First unit `pending`; every further unit `needs_review` (`repeat_purchase`) |
| Order cancelled or line refunded in Shopify before the email is sent | Send job cancels the delivery with a reason; no email, no fulfilment |
| Shopify unreachable at the pre-send order check | Send job retries (never skips the check) |
| Order contains only an Email Reading Automation product (no campaign line item) | No `campaign_deliveries` row created at all; reading flow proceeds completely independently |
| Order contains only a Campaign product (no reading product) | No `email_reading_deliveries` row created; campaign flow proceeds completely independently |
| Delivery already `sent`, then `orders/updated` or `orders/cancelled` replayed | Left untouched — already-sent email can't be unsent or re-scheduled |
| Duplicate webhook (same `X-Shopify-Webhook-Id` replayed) | Second request returns `{"message": "Already processed"}`, no duplicate side effects |

---

## Quick reference — endpoints & config

| Webhook | Route | Topic(s) |
|---|---|---|
| Purchase attribution | `POST /webhook/order-paid-campaign` | `orders/paid` |
| Same-day upgrade reschedule | `POST /webhook/order-updated-campaign` | `orders/updated` |
| Cancel / refund | `POST /webhook/order-cancelled-campaign` | `orders/cancelled`, `refunds/create` |

| Config key | Purpose | Default |
|---|---|---|
| `campaign_email.schedule.*` | Normal send window | 3–7 days |
| `campaign_email.expedite.*` | Same-day-upgrade send window | 1–24 hours |
| `campaign_email.cancel.enabled` | Master on/off for the cancel webhook | `true` |
| `campaign_email.fulfillment.enabled` | Auto-fulfill the Shopify line item after send | `true` |
| `campaign_email.queue.mail` | Queue name jobs run on | `campaign-emails-mail` |
| `campaign_email.review.reminder_hours` (`CAMPAIGN_EMAIL_REVIEW_REMINDER_HOURS`) | Hours after entry for each Needs Review reminder digest | `24,72,168` |
| `campaign_email.review.recurring_hours` (`CAMPAIGN_EMAIL_REVIEW_RECURRING_HOURS`) | Interval of the recurring digest after the last reminder | `168` |
| `campaign_email.review.order_tag` (`CAMPAIGN_EMAIL_REVIEW_ORDER_TAG`) | Internal Shopify order tag while any delivery is held; empty disables | `campaign-needs-review` |

---

## Part 6 — Needs Review walkthrough

1. **Create held entries.** Replay 4.2 with a quantity-3 line (or without `_campaign_key`). Open **Campaign Deliveries**: held rows show a "Manual review needed" panel with the reason, a plain next step and "Held for …".
2. **Digest.** With a queue worker running, one digest email per order goes to `CAMPAIGN_EMAIL_ADMIN_EMAIL` (if the address is unset, the deliveries page shows a warning). Reminders then follow at the configured hours via `php artisan campaign-emails:send-review-reminders` (scheduled hourly); run it by hand after moving `needs_review_at` back in tinker to see one. The filter **Held past reminders** lists long-waiting entries.
3. **Order tag.** The Shopify order is tagged `campaign-needs-review` while any of its deliveries is held (queued `SyncCampaignOrderReviewTagJob`), and untagged when the last one is released, cancelled, refunded or deleted. Nothing customer-visible is written to Shopify and no customer email is sent.
4. **Release / cancel.** On a held delivery choose **Release** (now, or at a chosen time; it must have an email and a resolved response) or **Cancel**. Tick several rows and use **Release selected** / **Cancel selected**: entries that cannot be released are skipped with their reason. The delivery records "Released by" / "Cancelled by". A delivery released after its due time sends on the next dispatcher run.
5. **Live order check.** Before the first send the job asks Shopify for the order. A cancelled order, a fully refunded line, or a unit above the remaining quantity is cancelled instead of emailed (extra units are refunded first, so unit 1 is blocked only when the whole line is refunded). An admin **Resend** of an already-sent delivery skips this check.
6. **Fulfilment per unit.** Sending a delivery fulfils exactly one unit of its line; held extras stay unfulfilled.
7. **Unlink / delete.** On the campaign page, unlinking a product or deleting the campaign is refused while any delivery for it is `pending`, `sending` or `needs_review`, with the count. A pending delivery whose product pairing no longer exists is moved to Needs Review (`product_not_linked`) by the dispatcher.
8. **Coverage gaps.** Link two Vip products (A to the campaign, B not) into one funnel. The campaign page then shows a **Coverage gaps** panel and a warning right after linking; the funnel preview/save API returns the same warnings. Nothing is blocked.
