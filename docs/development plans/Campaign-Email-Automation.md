# Campaign Email Automation — Production Plan

> **Historical plan.** Parts of this document describe the original design, in which an unresolvable line created a `failed` delivery and there was one delivery per order line. That has since changed: deliveries are per unit, unresolvable lines and repeat purchases are held in `needs_review`, refunds act per unit, and a live order check runs before the first send. See [ADR 0032](../adr/0032-campaign-delivery-per-unit-and-repeat-purchase-hold.md), [0033](../adr/0033-unresolvable-vip-lines-always-needs-review.md), [0034](../adr/0034-campaign-authorization-fixed-at-order-time.md), the [domain glossary](../domain/campaign-email-automation/CONTEXT.md) and [Email-Automation-Lifecycle-and-Deployment.md](../Email-Automation-Lifecycle-and-Deployment.md) §3a for current behaviour.

## Context

Scott runs marketing campaigns through **Klaviyo** that link to **unlisted Shopify products**. A customer clicks a product link in the campaign email, buys the product, and should receive an email built from AI-generated content specific to that campaign — even when the same product is reused across multiple campaigns. This is a **second, independent** email pipeline alongside the existing, production **Email Reading Automation** flow (`docs/development plans/Email-Reading-Webhook-Automation.md`), which **must not be modified or regressed** by this work.

Full glossary: [Campaign Email Automation domain](../domain/campaign-email-automation/CONTEXT.md). Architecture decisions with rationale: [ADR 0001](../adr/0001-campaign-flow-isolated-from-reading-flow.md), [ADR 0002](../adr/0002-campaign-attribution-via-line-item-property-fail-safe.md), [ADR 0003](../adr/0003-campaign-responses-pregenerated-not-live.md).

### The core problem this solves

Same Shopify product, multiple campaigns: Campaign A and Campaign B can both link to Product X. A purchase of Product X must resolve to exactly **one** campaign so the correct pre-generated response is picked — never guessed. Solved via a hidden line-item property (`_campaign_key`) carried on the cart permalink in the campaign email, read off the order webhook exactly the way the reading flow already reads customer question-answers today.

---

## Non-Regression Guarantees (hard requirement)

Mirrors the rule already enforced for the reading flow:

- **New routes only**: `order-paid-campaign`, `order-updated-campaign`, `order-cancelled-campaign` added to [routes/webhook.php](../../routes/webhook.php). Existing `/webhook/shopify`, `/webhook/order-paid`, `/webhook/order-paid-reading`, `/webhook/order-updated-reading`, `/webhook/order-cancelled-reading` **not touched**.
- **New controllers** in `app/Http/Controllers/Webhook/Campaign/` (or similar new subdir) — existing `ShopifyReadingWebhookController` and friends **not edited**, except the one deliberate refactor below.
- **One shared refactor, and only one**: the shipping-window scheduling logic currently inline in `ShopifyReadingWebhookController::resolveScheduledAtForOrder()`/`hasSameDayUpgrade()` gets extracted into `App\Services\Shopify\ShippingScheduleResolver`. This is a pure lift-and-call-site-swap — same inputs, same outputs, same config keys for the reading flow (`email_reading.schedule.*`, `email_reading.expedite.*`). Zero behavior change for Email Reading Automation.
- **New tables only**: `marketing_campaigns`, `campaign_products`, `campaign_product_responses`, `campaign_deliveries`. Zero ALTER on any existing table.
- **New queues**: `campaign-emails`, `campaign-emails-mail`. Existing `readings`, `readings-mail`, and all other queues unaffected.
- **Reused, not modified**: `shopify_webhook_events` table (insert new rows only, same schema), `App\Services\Shopify\OrderFulfillmentService::fulfillLineItems()` (called, not changed).

---

## Shopify-Side Setup (do this before any code runs)

1. **Product visibility** — set each campaign product's status to Shopify's native **Unlisted** (Admin → Products → select product(s) → status → Unlisted). Hides from search, collections, nav, Shop app, and third-party channels; still purchasable via direct URL. No code involved.

2. **Campaign link format** — every product link inside a Klaviyo campaign email must be a **cart permalink** with a Base64-encoded JSON `properties` param (not the `properties[key]=value` bracket syntax — that only works on the `/cart/add.js` AJAX endpoint, not permalinks):

   ```
   https://{shop}.myshopify.com/cart/{variant_id}:{quantity}?properties=<base64 of {"_campaign_key":"<campaign_key>"}>
   ```

   The `_` prefix hides the property from checkout, cart, and the order-confirmation email automatically (Shopify-managed) — it's still saved on the order and readable via the Admin API / webhook payload, exactly like the reading flow's question-properties today.

3. **One permalink per product** — Shopify only attaches permalink properties to the **first** product when a permalink lists multiple variants (comma-separated). A campaign promoting more than one unlisted product needs a **separate permalink/button per product** in the email. Combining them into one link silently drops attribution for every product after the first.

4. **No theme code required** for the mechanism itself. Optional: hiding `_campaign_key` from the cart page/drawer (not just checkout) needs a small theme Liquid filter — checkout hiding is automatic, cart-page rendering is the theme's job. Cosmetic only, not a functional blocker.

5. **Admin tooling to build** (see Critical Files below): a "copy campaign link" action per `campaign_products` row that generates the correctly Base64-encoded permalink — removes hand-encoding as a failure mode, since nobody should be building this URL by hand.

---

## Architecture

```
Admin (Laravel)                                    Klaviyo (Scott)
  ├─ create Marketing Campaign (campaign_key,         ├─ build campaign: audience, content, schedule
  │  status=draft)                                    ├─ paste generated permalink(s) as product links
  ├─ link Campaign Product(s) (campaign + product)     └─ send
  ├─ trigger "Generate Response" per Campaign Product
  │  (reuses EmailReadingGenerationService pattern)
  ├─ review/approve response
  └─ flip Marketing Campaign status → active

Customer clicks permalink → adds unlisted product to cart with hidden
  _campaign_key line-item property → checks out → Shopify fires orders/paid

Shopify → POST /webhook/order-paid-campaign
        → shopify.hmac middleware (reused, unchanged)
        → CampaignPaidWebhookController@handle
            ├─ persist row in shopify_webhook_events (shared, reused)
            ├─ for each line_item where product_id ∈ campaign_products:
            │     read `_campaign_key` from line_item.properties
            │     resolve → MarketingCampaign (must be status=active)
            │              → CampaignProduct (campaign + product_id)
            │              → CampaignProductResponse (must exist)
            │     on any resolution failure → create CampaignDelivery(status=failed),
            │       dispatch NotifyCampaignFailureJob, do NOT retry, do NOT fulfill
            │     on success → CampaignDelivery::firstOrCreate(shopify_line_item_id)
            ├─ compute scheduled_at ONCE per order via ShippingScheduleResolver
            │     (shared service, campaign_email.schedule.* config)
            └─ dispatch SendCampaignEmailJob(delivery_id)->delay(scheduled_at)
               only for freshly-created deliveries

SendCampaignEmailJob (queue: campaign-emails-mail)
    ├─ render CampaignEmailMail using the pre-generated CampaignProductResponse
    ├─ Mail::to(customer)->send()
    ├─ update CampaignDelivery.status = sent, sent_at = now
    └─ dispatch MarkCampaignOrderFulfilledJob

MarkCampaignOrderFulfilledJob (queue: campaign-emails-mail)
    └─ OrderFulfillmentService::fulfillLineItems($orderId, [$lineItemId])  — reused, unchanged
```

**Order-updated flow** (`/webhook/order-updated-campaign`): same same-day-shipping-upgrade detection as the reading flow — re-run `ShippingScheduleResolver`, re-delay `SendCampaignEmailJob` for any still-`pending`/`generated` deliveries on that order.

**Order-cancelled flow** (`/webhook/order-cancelled-campaign`): same dual-topic handling as the reading flow (`orders/cancelled` + `refunds/create` on one route, distinguished by `X-Shopify-Topic`) — cancels unsent deliveries for the whole order, or only the refunded line items on a partial refund. Already-`sent` deliveries are untouched.

---

## Critical Files (to create)

### Migrations

1. `create_marketing_campaigns_table` — `id`, `campaign_key` (string, unique), `klaviyo_campaign_id` (string, nullable — soft reference only, no FK), `name`, `status` (string, default `draft`), `timestamps`.
2. `create_campaign_products_table` — `id`, `marketing_campaign_id` (FK), `shopify_product_id` (bigint, indexed), `timestamps`. Unique on (`marketing_campaign_id`, `shopify_product_id`).
3. `create_campaign_product_responses_table` — `id`, `campaign_product_id` (FK, **unique**), `ai_response` (longText), `model_used`, `prompt_tokens`, `completion_tokens`, `generated_at`, `timestamps`.
4. `create_campaign_deliveries_table` — `id`, `shopify_order_id` (bigint, indexed), `shopify_line_item_id` (bigint, unique), `campaign_product_id` (FK, nullable — null when attribution fails before a pairing is resolved), `customer_email`, `customer_name`, `status` (`pending`/`generated`/`sent`/`failed`/`cancelled`), `scheduled_at`, `expedited_at`, `fulfilled_at`, `attempts`, `error_message`, `timestamps`.

### Models

- `app/Models/MarketingCampaign.php` — status constants, `scopeActive()`.
- `app/Models/CampaignProduct.php` — belongs to `MarketingCampaign`, has one `CampaignProductResponse`.
- `app/Models/CampaignProductResponse.php`.
- `app/Models/CampaignDelivery.php` — status constants, `markFailed()`, mirrors `EmailReadingDelivery`.

### Controllers (`app/Http/Controllers/Webhook/Campaign/`)

- `CampaignPaidWebhookController.php` — handles `orders/paid`.
- `CampaignOrderUpdatedWebhookController.php` — handles `orders/updated`.
- `CampaignOrderCancelledWebhookController.php` — handles `orders/cancelled` + `refunds/create`.

### Shared service (extracted, used by both contexts)

- `app/Services/Shopify/ShippingScheduleResolver.php` — `resolve(array $order, array $config): array{scheduledAt, isExpedited}`. Reading controller's call site is updated to call this instead of its own inline methods; behavior unchanged.

### Jobs (`app/Jobs/Campaign/`)

- `SendCampaignEmailJob.php` — queue `campaign-emails-mail`, mirrors `SendEmailReadingJob` retry/backoff (`tries=5`, `[30,120,300,900,1800]`).
- `MarkCampaignOrderFulfilledJob.php` — queue `campaign-emails-mail`, calls existing `OrderFulfillmentService`.
- `NotifyCampaignFailureJob.php` — queue `campaign-emails-mail`, mirrors `NotifyReadingFailureJob`.

### Mailables

- `app/Mail/CampaignEmailMail.php` — constructor takes `CampaignDelivery`, renders the linked `CampaignProductResponse.ai_response`.
- `app/Mail/CampaignFailureAdminMail.php`.

### Admin (new, minimal)

- CRUD for `MarketingCampaign` (create/edit `campaign_key`, `klaviyo_campaign_id`, `name`, `status`).
- Link/unlink `CampaignProduct` rows to a campaign.
- "Generate Response" action per `CampaignProduct` (reuses `EmailReadingGenerationService`'s OpenAI-call pattern against a campaign-specific prompt, not the per-customer question-driven prompt).
- "Copy campaign link" action per `CampaignProduct` — outputs the ready-to-paste Base64-encoded cart permalink.

### Config

- `config/campaign_email.php` — own `schedule.*`/`expedite.*` namespace (independently tunable from `email_reading.*`), queue names, admin notify email, OpenAI model/tokens (can default to the same `OPENAI_MODEL` env as the reading flow).

### Route additions to [routes/webhook.php](../../routes/webhook.php)

```php
Route::post('/order-paid-campaign', [CampaignPaidWebhookController::class, 'handle'])
    ->middleware('shopify.hmac')->name('webhook.shopify.campaign');

Route::post('/order-updated-campaign', [CampaignOrderUpdatedWebhookController::class, 'handle'])
    ->middleware('shopify.hmac')->name('webhook.shopify.campaign.updated');

Route::post('/order-cancelled-campaign', [CampaignOrderCancelledWebhookController::class, 'handle'])
    ->middleware('shopify.hmac')->name('webhook.shopify.campaign.cancelled');
```

---

## Attribution & Fail-Safe Contract

See [ADR 0002](../adr/0002-campaign-attribution-via-line-item-property-fail-safe.md) for full rationale. Summary for implementers:

| Condition | Behavior |
|---|---|
| `_campaign_key` missing from line item properties | `CampaignDelivery(status=failed, error_message="missing _campaign_key")`, admin notified, no fulfillment, no retry |
| `_campaign_key` doesn't match any `MarketingCampaign` | `status=failed, error_message="unknown campaign_key: {key}"`, same as above |
| Matched campaign's `status` isn't `active` | `status=failed, error_message="campaign not active: {key}"`, same as above |
| No `CampaignProductResponse` yet for the resolved pairing | `status=failed, error_message="no response generated for pairing"`, same as above |
| All resolve cleanly | proceed to scheduling + send |

Never guess a fallback campaign. Never retry a resolution failure (it's a data/config problem — the same webhook payload will fail identically on retry).

---

## Idempotency Guarantees

Same mechanisms as the reading flow:

- Webhook dedup via `X-Shopify-Webhook-Id` on the shared `shopify_webhook_events` table.
- `CampaignDelivery` keyed on unique `shopify_line_item_id` — job only dispatched when the row is freshly created.
- Fulfillment idempotent via `fulfilled_at` timestamp check before calling `OrderFulfillmentService`.

---

## Verification (manual, matching reading-flow convention)

1. Migration adds only the 4 new tables — verify via `php artisan migrate:status`.
2. Register the 3 new webhook subscriptions in Shopify admin (same topics as the reading flow, different URLs) — Shopify allows multiple subscriptions per topic, already proven by this repo's existing 3-way `orders/paid` split.
3. Register a test `MarketingCampaign` + `CampaignProduct`, generate a response, flip status to `active`.
4. Build a test permalink via the admin "copy campaign link" action, add to cart, complete a test purchase.
5. Confirm `campaign_deliveries` row created with `status=pending` → worker flips to `sent` → `MarkCampaignOrderFulfilledJob` fulfills the line item.
6. **Fail-safe test**: purchase the same unlisted product via a plain product-page URL (no `_campaign_key`). Confirm delivery lands as `status=failed`, admin notification fires, order stays unfulfilled.
7. **Regression check**: place an order containing only a reading product. Confirm `/webhook/order-paid-reading` behaves identically to before, and `/webhook/order-paid-campaign` receives the event (separate Shopify subscription) but creates zero campaign deliveries (no match).
8. `vendor/bin/pint --dirty --format agent` before commit.

---

## Out of Scope (deliberately dropped)

- **Klaviyo audience/list/segment management** for post-purchase buyer grouping — no current use case driving it; `campaign_deliveries`/`campaign_products` already capture campaign+product+customer+order if a reporting need shows up later. Revisit only if Scott asks for actual remarketing.
- **Laravel-managed Klaviyo campaign creation** — campaigns stay Klaviyo-native; Laravel never creates/schedules a Klaviyo campaign via API.
- **Live Klaviyo API calls during order processing** — the entire runtime pipeline (webhook → schedule → send → fulfill) has zero Klaviyo dependency.

## Skills Active During Implementation

Per project CLAUDE.md triggers: `laravel-best-practices`, `laravel-specialist`, `php-pro`, `engineering:architecture` (already applied above), `engineering:testing-strategy` (test plan before coding starts), `caveman` (communication compression).

## Items Still Needed Before Coding Starts

- Confirm admin UI location/pattern for the new CRUD screens (existing admin panel conventions — check `docs/` for the admin-panel redesign in progress before picking a UI pattern).
- Confirm `campaign_key` slug validation rules (URL-safe charset, max length, uniqueness enforcement point — DB unique constraint is the source of truth, but worth a friendly validation error in the admin form).
- Confirm admin notify email address for `CampaignFailureAdminMail` (can reuse `READINGS_ADMIN_EMAIL` or use a separate env var).
- Confirm test-strategy scope (project convention on the reading flow skipped automated tests per explicit user instruction — confirm whether that applies here too, or whether this flow gets feature tests).
