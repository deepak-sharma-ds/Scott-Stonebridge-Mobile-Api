# Email Reading Automation

> **SUPERSEDED (2026-10):** the delayed-job / status-dropdown behaviour described below was replaced by a dispatcher + claim model. See `Email-Automation-Lifecycle-and-Deployment.md` for the current lifecycle, webhook inbox and deployment steps.
>
> **Later additions not described below** (all in `Email-Automation-Lifecycle-and-Deployment.md`): Compliance Gate and Freshness Protocol (§7.1–7.2), **Customer History and the History Digest (§7.4, with its `READINGS_HISTORY_*` settings in §9 and §10.3a)**, delivery proof and open tracking (§8.1).

End-to-end automation that turns a paid Shopify order for a "reading" product into
an AI-generated, personalised email reading — generated immediately, then sent on a
delayed schedule. Includes a same-day **expedite** path driven by an `orders/updated`
webhook.

> Scope note: an "order fulfillment on send" step was prototyped and **removed**.
> This document describes the live flow only.

---

## 1. High-level flow

```
Shopify order paid
   │  POST /webhook/order-paid-reading      (orders/paid)
   ▼
ShopifyReadingWebhookController
   │  • verify HMAC (shopify.hmac)
   │  • dedup via shopify_webhook_events
   │  • match line items → email_reading_products
   │  • compute per-order scheduled_at (3–7 days, or 1–24h if same-day upgrade present)
   │  • create email_reading_deliveries row (status=pending)
   ▼
ProcessEmailReadingOrderJob        (queue: readings)  — dispatched immediately
   │  • validate required questions
   │  • EmailReadingGenerationService → OpenAI → ai_response (status=generated)
   ▼
SendEmailReadingJob                (queue: readings-mail) — delayed until scheduled_at
   │  • guard: only send when status=generated; no-op if already sent
   │  • Mail::to(customer)->send(EmailReadingMail)  (status=sent, sent_at)
   ▼
Customer inbox


Same-day upgrade bought later:
Shopify order edited (SAME DAY GUARANTEE - Via Email shipping line)
   │  POST /webhook/order-updated-reading   (orders/updated)
   ▼
ShopifyReadingOrderUpdatedWebhookController
   • detect upgrade shipping line
   • pull scheduled_at forward to random time within 1–24h, stamp expedited_at
   • re-dispatch SendEmailReadingJob with shorter delay
   • original 3–7 day job self-neutralises (status guard)
```

---

## 2. Routes & middleware

`routes/webhook.php`:

| Method | URI | Controller | Shopify topic | Middleware |
|---|---|---|---|---|
| POST | `/webhook/order-paid-reading` | `ShopifyReadingWebhookController@handle` | `orders/paid` | `shopify.hmac` |
| POST | `/webhook/order-updated-reading` | `ShopifyReadingOrderUpdatedWebhookController@handle` | `orders/updated` | `shopify.hmac` |

- `shopify.hmac` → `App\Http\Middleware\VerifyShopifyWebhookHmac` (registered in `bootstrap/app.php`).
  Verifies the `X-Shopify-Hmac-Sha256` header against `config('email_reading.shopify_webhook_secret')`.
  When `config('email_reading.hmac_enabled')` is false (dev default), traffic passes through and
  `shopify_hmac_valid` request attribute is recorded for audit.
- Both topics must be registered to these URLs in the Shopify admin (operational, user-side).

---

## 3. Data model

### `email_reading_products`
Catalogue of which Shopify products are "reading" products and how to generate them.

| Column | Notes |
|---|---|
| `shopify_product_id` (unique) | matched against order line items |
| `name`, `slug` | |
| `questions_schema` (json) | array of slots `{ key, label, required }` used for validation & prompt vars |
| `prompt_template` (longtext) | Blade template rendered with customer answers |
| `email_subject` | |
| `email_view` (nullable) | Blade view override; falls back to `config('email_reading.default_view')` |
| `model` (nullable) | per-product OpenAI model override |
| `max_tokens` (default 1500) | |
| `is_active` | `active()` scope filters on this |

### `shopify_webhook_events`
Audit + idempotency log for every inbound webhook.

| Column | Notes |
|---|---|
| `topic` | `orders/paid`, `orders/updated`, … |
| `shopify_order_id` | |
| `shopify_webhook_id` (unique, nullable) | Shopify's event id — duplicate retries short-circuit on this |
| `payload` (longtext) | raw body |
| `hmac_valid` | |
| `received_at` | |

### `email_reading_deliveries`
One row per reading line item; the unit the jobs operate on.

| Column | Notes |
|---|---|
| `shopify_order_id` (index) | shared across an order's line items |
| `shopify_line_item_id` (unique) | natural idempotency key; `firstOrCreate` target |
| `email_reading_product_id` (fk) | |
| `customer_email`, `customer_name` | |
| `questions` (json) | normalised snapshot of line-item properties |
| `ai_response` (longtext) | generated reading |
| `prompt_tokens`, `completion_tokens`, `model_used` | usage telemetry |
| `status` (index) | `pending → generated → sent` / `failed` |
| `error_message`, `attempts` | |
| `sent_at` | |
| `tracking_token` (unique) | permanent UUID for the open-tracking pixel; survives resends |
| `message_id`, `smtp_response`, `dispatched_at` | Delivery Proof captured by the `MessageSent` listener |
| `send_history` (json) | earlier sends archived on resend |
| `opened_at`, `last_opened_at`, `open_count`, `opened_client_type`, `opened_ip`, `opened_user_agent` | open-tracking telemetry (`direct`/`proxy`) |
| `scheduled_at` *(migration `add_scheduled_at_…`)* | per-order send time |
| `expedited_at` *(migration `add_expedited_at_…`)* | set once when same-day expedite applied |

Status constants live on `App\Models\EmailReadingDelivery`:
`STATUS_PENDING`, `STATUS_GENERATED`, `STATUS_SENT`, `STATUS_FAILED`.

---

## 4. Components

### Controller — `ShopifyReadingWebhookController` (orders/paid)
1. Parse body, resolve `orderId`, `webhookId`, `topic`, `hmacValid`.
2. Bail 200 if no order id.
3. **Test allowlist guard** — if `config('email_reading.test_emails')` is non-empty, only process
   orders whose customer email is in the list (temporary safety while testing in production).
4. **Dedup** — return early if `shopify_webhook_id` already seen.
5. Persist `ShopifyWebhookEvent`.
6. Match line-item `product_id`s against active `EmailReadingProduct`s; bail if none.
7. Compute `scheduled_at` once per order (see §5).
8. For each matching line item, `firstOrCreate` a delivery keyed by `shopify_line_item_id`,
   snapshot properties via `mapProperties()`, and dispatch `ProcessEmailReadingOrderJob`
   only when the row was newly created (`wasRecentlyCreated`).

`mapProperties()` converts Shopify `{name,value}` line-item properties into a lookup map:
normalised key (e.g. `"You & Me Details"` → `you_me_details`), a positional alias (`q1`, `q2`, …),
and a verbatim `_raw` copy.

### Controller — `ShopifyReadingOrderUpdatedWebhookController` (orders/updated)
Handles the same-day upgrade bought after the original order:
1. Same parse / allowlist / dedup / event-persist as above.
2. Bail 200 if `config('email_reading.expedite.enabled')` is false.
3. `hasSameDayUpgrade()` — scans `order.shipping_lines`, ignores `is_removed`, matches
   each line's `title` **or** `code` (case-insensitive) against
   `config('email_reading.expedite.shipping_titles')`. Bail 200 if absent.
4. Load this order's deliveries with `status ∈ {pending, generated}` and `expedited_at IS NULL`.
   Bail 200 if none (already sent / already expedited / nothing to do).
5. Compute the pulled-forward time once per order (random 1–24h; reuse an existing
   `expedited_at` row's `scheduled_at` on replays).
6. Per delivery: `forceFill(['scheduled_at' => $expeditedAt, 'expedited_at' => now()])`,
   then re-dispatch `SendEmailReadingJob` (delayed if future).

### Jobs
- **`ProcessEmailReadingOrderJob`** *(queue `readings`, tries 3, dispatched immediately)*
  Validates required questions (`missingRequiredQuestions()`), calls
  `EmailReadingGenerationService::generate()`, then dispatches `SendEmailReadingJob`
  delayed until `scheduled_at`. Missing required answers → `markFailed` + `NotifyReadingFailureJob`.
- **`SendEmailReadingJob`** *(queue `readings-mail`, tries 5)*
  **Status guard is the core safety mechanism:** no-ops if `status === sent`, and only sends
  when `status === generated`. Sends `EmailReadingMail`, flips to `sent` + stamps `sent_at`.
  On failure → `markFailed` + `NotifyReadingFailureJob`.
- **`NotifyReadingFailureJob`** — notifies `config('email_reading.admin_notify_email')`.

### Service — `EmailReadingGenerationService`
Renders `prompt_template` via Blade with `customer_name` + question answers, calls OpenAI
(`temperature 0.7`, per-product model + `max_tokens` overrides), stores `ai_response` and usage,
sets `status = generated`. Empty/failed completion throws (job retries).

### Mail — `EmailReadingMail`
Uses `product.email_view` or `config('email_reading.default_view')` (`mail.email-reading`),
subject from `product.email_subject`. A saved delivery is tagged with `X-Delivery-Type: reading` / `X-Delivery-Id` and ends with the open-tracking pixel; unsaved previews and "Send Test to Me" are untagged and pixel-free. See *Email-Automation-Lifecycle-and-Deployment* §8.1.

---

## 5. Scheduling logic

`scheduled_at` is computed **once per order** and persisted on the delivery row, so retries and
duplicate webhooks never re-randomise the send time (all line items in an order send together).

`ShopifyReadingWebhookController::resolveScheduledAtForOrder($orderId, $sameDay)`:

1. **Reuse** any existing non-null `scheduled_at` for the order (idempotency on replay).
2. If `$sameDay` (upgrade present at purchase time) → random within
   `expedite.min_hours`–`expedite.max_hours` (default **1–24h**).
3. Else if `schedule.enabled` is false → `null` (send immediately — pre-scheduling behavior).
4. Else → random within `schedule.min_days`–`schedule.max_days` (default **3–7 days**).

`ProcessEmailReadingOrderJob` applies `->delay($scheduled_at)` only when it is in the future;
`null`/past means send immediately.

### Same-day expedite without jobs-table surgery
When the upgrade arrives **after** purchase (`orders/updated`), the original 3–7 day
`SendEmailReadingJob` is **not** deleted. Instead a fresh job is dispatched with the shorter
delay. The expedited copy fires first → sends → flips `sent`. The stale original fires days
later, sees `status = sent`, and returns early. No double-send; no fragile queue manipulation.
`expedited_at` guarantees the expedite is computed and re-dispatched **once per order** despite
repeated `orders/updated` events and Shopify retries.

---

## 6. Configuration — `config/email_reading.php`

| Key | Env | Default | Purpose |
|---|---|---|---|
| `hmac_enabled` | `SHOPIFY_WEBHOOK_HMAC_ENABLED` | `false` | enforce HMAC in middleware |
| `shopify_webhook_secret` | `SHOPIFY_WEBHOOK_SECRET` | — | HMAC secret |
| `openai_model` | `OPENAI_MODEL` | `gpt-4.1-mini` | default model |
| `max_tokens` | `READINGS_MAX_TOKENS` | `1500` | |
| `system_prompt` | `READINGS_SYSTEM_PROMPT` | Scott persona | system message |
| `queue.connection` | `READINGS_QUEUE_CONNECTION` / `QUEUE_CONNECTION` | `database` | |
| `queue.process` | `READINGS_QUEUE` | `readings` | generation queue |
| `queue.mail` | `READINGS_MAIL_QUEUE` | `readings-mail` | send queue |
| `admin_notify_email` | `READINGS_ADMIN_EMAIL` → `ADMIN_EMAIL` → `CONTACT_ADMIN_EMAIL` → `MAIL_FROM_ADDRESS` | — | failure recipient |
| `default_view` | `READINGS_DEFAULT_VIEW` | `mail.email-reading` | mail Blade view |
| `schedule.enabled` | `READINGS_SCHEDULE_ENABLED` | `true` | hold-and-delay sends |
| `schedule.min_days` / `max_days` | `READINGS_SCHEDULE_MIN_DAYS` / `_MAX_DAYS` | `3` / `7` | standard window |
| `expedite.enabled` | `READINGS_EXPEDITE_ENABLED` | `true` | same-day path on/off |
| `expedite.min_hours` / `max_hours` | `READINGS_EXPEDITE_MIN_HOURS` / `_MAX_HOURS` | `1` / `24` | expedite window |
| `expedite.shipping_titles` | `READINGS_EXPEDITE_SHIPPING_TITLES` | `SAME DAY GUARANTEE - Via Email` | pipe-delimited; matched on title+code |
| `test_emails` | `READINGS_TEST_EMAILS` | empty | comma-list allowlist; empty = process all |

---

## 7. Queues

Dedicated queues isolate readings from unrelated work (chatbot `ai`, etc.):

```
php artisan queue:work --queue=readings,readings-mail
```

`readings` runs generation (OpenAI, slower); `readings-mail` runs delayed sends and failure
notifications. Both use `config('email_reading.queue.connection')` (database by default).

---

## 8. Idempotency & safety summary

- **Webhook dedup** — `shopify_webhook_id` unique; Shopify retries of the same event no-op.
- **Delivery dedup** — `shopify_line_item_id` unique; only `wasRecentlyCreated` dispatches.
- **Send guard** — `SendEmailReadingJob` only sends `generated`, no-ops on `sent`.
- **Per-order scheduling** — `scheduled_at` computed once, reused on replay.
- **Expedite once** — `expedited_at` flag prevents re-expedite on repeated `orders/updated`.
- **Failure isolation** — generation/send failures mark the row `failed` and notify admin without
  affecting other line items or orders.
- **Feature toggles** — `schedule.enabled` and `expedite.enabled` allow disabling either behavior
  with no code change.

---

## 9. Key files

| File | Role |
|---|---|
| `routes/webhook.php` | route definitions |
| `app/Http/Middleware/VerifyShopifyWebhookHmac.php` | HMAC verification |
| `app/Http/Controllers/Webhook/ShopifyReadingWebhookController.php` | orders/paid handler |
| `app/Http/Controllers/Webhook/ShopifyReadingOrderUpdatedWebhookController.php` | orders/updated expedite handler |
| `app/Jobs/EmailReading/ProcessEmailReadingOrderJob.php` | generation + schedule dispatch |
| `app/Jobs/EmailReading/SendEmailReadingJob.php` | delayed send (status guard) |
| `app/Jobs/EmailReading/NotifyReadingFailureJob.php` | admin failure notice |
| `app/Services/EmailReading/EmailReadingGenerationService.php` | OpenAI generation |
| `app/Mail/EmailReadingMail.php` | customer email |
| `app/Listeners/CaptureSentEmailMetadata.php` | stores Message-ID / SMTP response / send history |
| `app/Http/Controllers/EmailTrackingController.php` | open-tracking pixel endpoint |
| `app/Support/OpenClientClassifier.php` | direct vs proxy open classification |
| `app/Models/EmailReadingProduct.php` | product catalogue + `active()` scope |
| `app/Models/EmailReadingDelivery.php` | delivery row + `normalizeKey()` |
| `app/Models/ShopifyWebhookEvent.php` | webhook audit/dedup |
| `config/email_reading.php` | all tunables |
| `database/migrations/2026_06_09_102024_create_email_reading_tables.php` | base tables |
| `database/migrations/2026_06_19_063158_add_scheduled_at_to_email_reading_deliveries.php` | scheduling column |
| `database/migrations/2026_06_19_112442_add_expedited_at_to_email_reading_deliveries.php` | expedite column |
