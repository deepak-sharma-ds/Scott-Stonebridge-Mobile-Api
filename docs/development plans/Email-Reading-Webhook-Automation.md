# Email Reading Webhook Automation — Production Plan

## Context

Scott Stonebridge sells **email reading products** on Shopify (e.g. _Future Two Question Email Reading_, _Platinum Five Question Email Reading_). At checkout, customer fills product-specific questions (captured as Shopify line-item `properties[]`). After payment, Shopify must POST the order to this Laravel API. Laravel must:

1. Verify webhook authenticity (HMAC).
2. Detect which line items are email-reading products.
3. Pull captured questions from line-item `properties`.
4. Generate the reading via OpenAI (reuse existing chatbot OpenAI infra).
5. Email the reading to customer.
6. Be idempotent, queued, retryable, fully traceable on failure.

Product set today (8 products, from xlsx — `Sheet1`):

| Product                                         | Required question slots           |
| ----------------------------------------------- | --------------------------------- |
| Future Two Question Email Reading               | Q1, Q2                            |
| Gold Three Question Email Reading               | Q1, Q2, Q3                        |
| Love & Relationships Two Question Email Reading | Name+DOB+Connection, Q1, Q2       |
| Messages From Heaven Two Question Email Reading | Name+Connection, Q1, Q2           |
| Platinum Five Question Email Reading            | Q1, Q2, Q3, Q4, Q5                |
| Silver One Question Email Reading               | Q1                                |
| You & Me Love Reading                           | Name+DOB, Connection, Q1          |
| In-Depth 12 Month Year Ahead Astrology Outlook  | DOB, City of birth, Time of birth |

Product roster will grow → product identification must be **DB-driven, not hardcoded**.

Sample webhook payload (from user) shows line items carry `properties: [{name:"Future Q1", value:"..."}]`. That is the data source.

---

## Non-Regression Guarantees (hard requirements)

User rule: existing webhooks + flows must stay untouched. Enforced by:

- **New route only**: `/webhook/order-paid-reading` added; existing `/webhook/shopify` and `/webhook/order-paid` ([routes/webhook.php:10-12](routes/webhook.php#L10)) **not touched, not renamed, not re-ordered**.
- **New controller class** in new subdir `app/Http/Controllers/Webhook/`. Legacy `app/Http/Controllers/ShopifyController.php` (handles `handleAppointmentBookingWebhook` + `orderPaid` for meditation-audio entitlements) **not edited**.
- **HMAC middleware** scoped to new route only — added via inline `->middleware('shopify.hmac')`. Not applied globally. Existing webhooks keep current (no-HMAC) behavior; user can opt them in later as separate task.
- **CSRF** already excluded for `webhook/*` ([bootstrap/app.php:17](bootstrap/app.php#L17)) — pattern matches new route, no edit needed there. Only middleware alias registration block ([bootstrap/app.php:24+](bootstrap/app.php#L24)) gets one new alias line — additive, no removal.
- **No edits** to: existing AI services, `ChatbotService`, `AIResponseService`, `CustomerEntitlement`, `Package`, mail templates, queue config, openai config, existing migrations.
- **DB**: only new tables added. Zero ALTER on existing tables. Zero migration touching any existing column.
- **Queues**: new queue names `readings`, `readings-mail` — workers must be started for them. Existing `ai`, `sales`, `recovery`, `sync`, `analytics` queues unaffected.

## Shopify Webhook Topic

Correct topic = **`orders/paid`** (fires after payment captured, post-`orders/create`). Matches user requirement "after order create i.e payment done". Sample payload user provided has `financial_status: "paid"` + `fulfillment_status: "fulfilled"` confirming this topic shape.

Register in Shopify admin → Settings → Notifications → Webhooks:

- Event: **Order payment**
- Format: JSON
- URL: `https://<api-domain>/webhook/order-paid-reading`
- API version: latest stable
- Generated secret → goes into `.env` as `SHOPIFY_WEBHOOK_SECRET`.

Do NOT subscribe `orders/create` — would fire pre-payment + risk sending readings for unpaid/cancelled orders.

## Architecture (aligns with existing project conventions)

```
Shopify → POST /webhook/order-paid-reading
        → VerifyShopifyWebhookHmac middleware (HMAC SHA256, constant-time compare)
        → ShopifyReadingWebhookController@handle
            ├─ persist raw payload row in `shopify_webhook_events` (audit + dedup)
            ├─ for each line_item where product_id ∈ email_reading_products table:
            │     dispatch ProcessEmailReadingOrderJob(event_id, line_item_id)
            └─ return 200 immediately (Shopify retries on non-2xx)

Queue worker (queue: `readings`, connection: redis)
  ProcessEmailReadingOrderJob
    ├─ load EmailReadingProduct config (questions schema + prompt template ref)
    ├─ extract properties → validate required slots present
    ├─ build OpenAI prompt (Blade template + injected questions/customer)
    ├─ call OpenAI via existing AIResponseService::complete() pattern
    ├─ persist EmailReadingDelivery row (status=generated)
    ├─ dispatch SendEmailReadingJob (queue: `readings-mail`)
    └─ on failure → fail with backoff, leaves row status=failed + error_message

SendEmailReadingJob
    ├─ render EmailReadingMail Mailable (Blade view with AI response)
    ├─ Mail::to(customer)->send()
    └─ update EmailReadingDelivery.status = sent, sent_at = now
```

**Why separate webhook from existing `/webhook/order-paid`**: that endpoint handles meditation-audio entitlements (`CustomerEntitlement::updateOrCreate`). Mixing flows risks regression. Hard project rule: don't break working code.

**Reuse, do not duplicate**:

- OpenAI wrapper → reuse `App\Services\AI\AIResponseService` (or thin wrapper `EmailReadingGenerationService` that internally calls it). Signature: `complete(array $messages, IntentDTO $intent, array $products = []): AIResponseDTO` ([app/Services/AI/AIResponseService.php:22](app/Services/AI/AIResponseService.php#L22)).
- Prompt builder pattern → mirror `App\Services\AI\PromptBuilderService` (Blade-rendered system prompt).
- Mailable pattern → mirror [app/Mail/BookingConfirmationMail.php](app/Mail/BookingConfirmationMail.php).
- Webhook CSRF exclusion already in place via `webhook/*` in [bootstrap/app.php:17](bootstrap/app.php#L17).

---

## Critical Files (to create / modify)

### Create

1. **Migration** `database/migrations/2026_06_09_120000_create_email_reading_tables.php`
   - `email_reading_products` (dynamic product registry):
     - `id`, `shopify_product_id` (bigint, unique, indexed)
     - `name` (string)
     - `slug` (string, unique) — stable internal key e.g. `future-two-question`
     - `questions_schema` (json) — array of `{key, label, required:bool, validation?}` so admin can add/remove slots without code change. Example for _Future Two Q_: `[{"key":"q1","label":"Question 1","required":true},{"key":"q2","label":"Question 2","required":true}]`
     - `prompt_template` (text) — Blade-renderable prompt string for OpenAI; references `{{ $q1 }}` etc.
     - `email_subject` (string)
     - `email_view` (string, nullable) — Blade view path, default `mail.email-reading`
     - `model` (string, nullable) — override OpenAI model
     - `max_tokens` (int, default 1500)
     - `is_active` (bool, default true)
     - `timestamps`
   - `shopify_webhook_events` (raw audit + dedup):
     - `id`, `topic` (string e.g. `orders/paid`), `shopify_order_id` (bigint, indexed), `shopify_webhook_id` (string, nullable, unique) — from `X-Shopify-Webhook-Id` header for dedup
     - `payload` (longText / json)
     - `hmac_valid` (bool)
     - `received_at`, `timestamps`
     - unique key on `(topic, shopify_order_id)` to make replays cheap to detect
   - `email_reading_deliveries` (per-line-item state):
     - `id`, `shopify_order_id` (bigint, indexed), `shopify_line_item_id` (bigint, unique) — natural idempotency key
     - `email_reading_product_id` (FK)
     - `customer_email`, `customer_name`
     - `questions` (json) — captured properties snapshot
     - `ai_response` (longText, nullable)
     - `prompt_tokens`, `completion_tokens`, `model_used` (nullable)
     - `status` (enum-string: `pending`, `generated`, `sent`, `failed`)
     - `error_message` (text, nullable)
     - `attempts` (unsigned tinyint, default 0)
     - `sent_at` (nullable)
     - `timestamps`

2. **Models** `app/Models/EmailReadingProduct.php`, `ShopifyWebhookEvent.php`, `EmailReadingDelivery.php` — cast `questions_schema`, `payload`, `questions` to array via `casts()` method (Laravel 11 style, per project convention).

3. **Middleware** `app/Http/Middleware/VerifyShopifyWebhookHmac.php`
   - Reads `X-Shopify-Hmac-Sha256`, computes `base64_encode(hash_hmac('sha256', $raw, $secret, true))`, `hash_equals` compare.
   - Reads `php://input` ONCE via `$request->getContent()` (Laravel caches it; safe).
   - On mismatch → 401 + log to `shopify_webhooks` channel.
   - Register alias `shopify.hmac` in [bootstrap/app.php](bootstrap/app.php) middleware aliases block.

4. **Controller** `app/Http/Controllers/Webhook/ShopifyReadingWebhookController.php`
   - Inside `app/Http/Controllers/Webhook/` (new subfolder; clean separation from legacy `ShopifyController`).
   - `handle(Request $request)`:
     - dedup via `X-Shopify-Webhook-Id` → if event row exists, return 200 noop.
     - store `shopify_webhook_events` row with raw payload.
     - filter line items whose `product_id` matches a row in `email_reading_products WHERE is_active=1`.
     - for each match → `EmailReadingDelivery::firstOrCreate(['shopify_line_item_id'=>...], [...]) ` (idempotent).
     - dispatch `ProcessEmailReadingOrderJob::dispatch($delivery->id)` only when row was just created.
     - return 200 fast (<1s; all heavy lifting queued).
   - Inject services via constructor.

5. **Route** add to [routes/webhook.php](routes/webhook.php):

   ```php
   Route::post('/order-paid-reading', [ShopifyReadingWebhookController::class, 'handle'])
       ->middleware('shopify.hmac')
       ->name('webhook.shopify.reading');
   ```

6. **Service** `app/Services/EmailReading/EmailReadingGenerationService.php`
   - `generate(EmailReadingDelivery $delivery): void` — builds messages array, calls `AIResponseService::complete()`, persists response.
   - Builds an `IntentDTO` with name = `'email_reading'` so existing logging stays coherent.
   - Renders `prompt_template` field via `Blade::render($product->prompt_template, $delivery->questions + ['customer_name'=>...])`.

7. **Job** `app/Jobs/EmailReading/ProcessEmailReadingOrderJob.php`
   - `$tries = 3`, `backoff()` returns `[60, 300, 900]` (1m, 5m, 15m).
   - Constructor `public int $deliveryId`.
   - `handle(EmailReadingGenerationService $svc)` → loads delivery; validates required questions per `questions_schema`; **if any required slot missing → mark `failed`, dispatch `NotifyReadingFailureJob`, do not retry, do not call OpenAI**; otherwise call service and on success dispatch `SendEmailReadingJob`.
   - Missing-slot validation throws `MissingReadingQuestionsException` — caught at top of handle, sets `status=failed` + `error_message`, fires admin notification, and `return` (no rethrow → no retry on a data-integrity issue).
   - `failed(\Throwable $e)` → marks delivery status=failed, stores `$e->getMessage()`, logs, dispatches `NotifyReadingFailureJob` (covers OpenAI / unexpected errors after retries exhausted).
   - On queue `readings`.

7a. **Job** `app/Jobs/EmailReading/NotifyReadingFailureJob.php`

- Sends `ReadingFailureAdminMail` to `config('email_reading.admin_notify_email')`.
- Payload: order_id, line_item_id, customer_email, product name, reason, error_message.
- Tries = 3, low priority queue `readings-mail`.

8. **Job** `app/Jobs/EmailReading/SendEmailReadingJob.php`
   - $tries = 5, exponential backoff.
   - `handle()` sends Mailable, updates delivery.
   - On queue `readings-mail`.

9. **Mailables**
   - `app/Mail/EmailReadingMail.php` — customer-facing. Constructor: `EmailReadingDelivery $delivery`. View `resources/views/mail/email-reading.blade.php`. Subject pulled from `email_reading_products.email_subject`. Email HTML must use `<style>` block in `<head>` (per project rule: no inline `style=""` attrs / no inline `<script>`).
   - `app/Mail/ReadingFailureAdminMail.php` — admin alert. View `resources/views/mail/reading-failure-admin.blade.php`. Plain summary + link/IDs for ops team.

10. **Config** `config/email_reading.php`
    - `'queue'` → `['process' => 'readings', 'mail' => 'readings-mail', 'connection' => env('READINGS_QUEUE_CONNECTION','redis')]`
    - `'shopify_webhook_secret'` → `env('SHOPIFY_WEBHOOK_SECRET')`
    - `'openai_model'` → `env('OPENAI_MODEL', 'gpt-4.1-mini')` — reuse existing global model env. Per-product DB column overrides if set.
    - `'max_tokens'` default
    - `'from_address'`, `'from_name'` (fallback to mail.from)
    - `'admin_notify_email'` → `env('READINGS_ADMIN_EMAIL')` — recipient for failure alerts.

11. **Seeder** `database/seeders/EmailReadingProductSeeder.php`
    - Seeds the 8 products from xlsx with **real `shopify_product_id` values supplied by user**. User to provide full list of 8 IDs (one already known: `7939025469614` = _Future Two Question Email Reading_ from sample payload).
    - User also supplies final `prompt_template` per product (verbatim insert).
    - User supplies final `email_subject` per product.
    - Seeder will be filled in implementation phase once user provides the spreadsheet of {shopify_product_id, slug, prompt_template, email_subject, questions_schema} per product.

12. **.env additions** (document in plan, not committed):
    - `SHOPIFY_WEBHOOK_SECRET=` — generated when registering Shopify webhook
    - `READINGS_QUEUE_CONNECTION=redis` (prod) / `database` (local; matches existing `CHATBOT_QUEUE_CONNECTION` pattern in .env:180)
    - `READINGS_ADMIN_EMAIL=` — admin failure alerts
    - Existing `OPENAI_MODEL` (`gpt-4.1-mini`) reused. User can switch to `gpt-4.1` later by editing .env or by setting per-product `model` column.

13. **Tests** — **explicitly skipped per user instruction** (no unit, no feature, no Tinker runs against DB). Manual smoke-test only at verification stage.

### Modify

- [routes/webhook.php](routes/webhook.php) — add new route.
- [bootstrap/app.php](bootstrap/app.php) — register `shopify.hmac` middleware alias near line 24.
- [config/queue.php](config/queue.php) — no change needed; queues are name-based on the existing connection.

### Do NOT touch

- Existing `ShopifyController::orderPaid` ([app/Http/Controllers/ShopifyController.php:168](app/Http/Controllers/ShopifyController.php#L168)) — meditation-audio entitlement flow. Untouched.
- Existing chatbot services, conversation tables. Reused read-only.

---

## Identifying Email Reading Products (the dynamic part the user asked about)

**Identifier: `shopify_product_id` (bigint).** Reasons:

- Stable across product title/handle edits in Shopify.
- Already present in every webhook line item (`line_items[].product_id`).
- Webhook in user's sample has product_id `7939025469614` matching _Future Two Question Email Reading_.

**Dynamic management:**

- All product IDs live in `email_reading_products` table — admin/dev updates via Tinker, seeder, or future admin UI without code deploy.
- Add new product = insert row (`shopify_product_id`, `questions_schema`, `prompt_template`). Webhook auto-detects on next order.
- Deactivate = `is_active=false`. Past deliveries unaffected.
- Schema-driven question slots mean a future _Seven Question Reading_ needs zero code changes.

Alternative considered: matching by Shopify product `tag` (like existing `Package::shopify_tag` pattern). Rejected because `tag` isn't always on webhook line items and is mutable from Shopify admin — riskier than ID.

---

## Failure Tracing & Observability

Per user requirement ("if webhook fails we can trace it"):

1. **Every inbound webhook** → row in `shopify_webhook_events` with raw payload + `hmac_valid` flag. Survives even if downstream blows up.
2. **Every delivery** → row in `email_reading_deliveries` with `status` transitions (`pending` → `generated` → `sent` | `failed`) + `error_message` + `attempts`.
3. **Failed jobs** → Laravel's standard `failed_jobs` table catches anything that exhausts retries.
4. **Logging** → reuse existing `shopify_webhooks` log channel (already configured for current ShopifyController). Add structured context: `order_id`, `line_item_id`, `delivery_id`.
5. **Retries** → 3 attempts on processing, 5 on email send, exponential backoff.

---

## Idempotency Guarantees

- Webhook handler: dedup by `X-Shopify-Webhook-Id` header → won't double-process Shopify retries.
- Job dispatch: `EmailReadingDelivery` row keyed on unique `shopify_line_item_id` — only dispatch when row freshly created (firstOrCreate `wasRecentlyCreated`).
- AI generation: gated by `status != 'pending'` check at job start.

---

## Verification (manual only — no automated tests)

1. **Migration runs cleanly** — `php artisan migrate` adds only the 3 new tables. Existing tables untouched (verify via `php artisan migrate:status`).
2. **Seeder** — run `php artisan db:seed --class=EmailReadingProductSeeder` once user supplies the 8 product rows.
3. **Local dry-run** — curl POST to `/webhook/order-paid-reading` with `X-Shopify-Hmac-Sha256` header computed off `SHOPIFY_WEBHOOK_SECRET` + user's sample JSON payload. Expect `200`.
4. **Inspect rows** — check `shopify_webhook_events` (one row, `hmac_valid=true`) and `email_reading_deliveries` (one row per matched reading line item, status `pending`).
5. **Run worker** — `php artisan queue:work --queue=readings,readings-mail` → watch delivery flip `pending → generated → sent`.
6. **Mail trap** — set `MAIL_MAILER=log` locally; confirm rendered email in `storage/logs/laravel.log`.
7. **Pint** — `vendor/bin/pint --dirty --format agent` before commit (project rule).
8. **Shopify staging** — register webhook (topic `orders/paid`), place a test order with a reading product, confirm customer email arrives + admin failure email path tested by intentionally omitting a required question on a separate test order.
9. **Regression check** — place an order with only meditation-audio (no reading products). Confirm existing `/webhook/order-paid` still entitles correctly AND new `/webhook/order-paid-reading` records the event but creates zero deliveries (no match). Both webhooks coexist.

---

## Decisions Locked-In

- **OpenAI model**: env-driven (`OPENAI_MODEL`, currently `gpt-4.1-mini`). Per-product `model` column overrides if needed. User can swap globally by editing .env.
- **Prompt templates**: user supplies final per-product templates; stored verbatim in `email_reading_products.prompt_template`.
- **Product IDs**: user supplies all 8 real `shopify_product_id` values; seeder ships with real data.
- **Missing required questions**: delivery marked `failed`, admin alerted via `ReadingFailureAdminMail`, no retry, no AI call, no customer email. Manual ops follow-up.

## Out of Scope (deferred / future tasks)

- **Admin listing UI** for sent reading emails + delivery status + replay/resend — user requested as separate later phase. Data model (`email_reading_deliveries` + `shopify_webhook_events`) is already designed to support it; UI ships in a follow-up plan.
- **HMAC backfill** for existing `/webhook/shopify` + `/webhook/order-paid` — separate task; current behavior preserved.
- **Automated tests** — skipped per user instruction (no PHPUnit, no Tinker DB writes).

## Skills Active During Implementation

Auto-activate on coding phase per project CLAUDE.md triggers:

- `laravel-best-practices` — Laravel PHP writing (controllers, models, migrations, jobs, requests).
- `laravel-specialist` — queues, Eloquent, API resources.
- `php-pro` — PHP 8.x strict typing, DTOs.
- `engineering:architecture` + `engineering:system-design` — service boundaries (already applied in this plan).
- `caveman` — communication compression (active now).

## Items Still Needed From User Before Coding Starts

- Full list of 8 `shopify_product_id` values + matching `slug` + `prompt_template` + `email_subject` (one spreadsheet/list).
- Email design / branding HTML for customer-facing reading email.
- Admin notification recipient address (`READINGS_ADMIN_EMAIL`).
- Shopify webhook secret (after registering webhook on Shopify side).
