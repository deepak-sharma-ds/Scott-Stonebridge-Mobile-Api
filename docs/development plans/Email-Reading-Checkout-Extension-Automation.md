# Email Reading Checkout Extension Migration — Production Plan

## Context

Scott's shop is now on **Shopify Plus**, which unlocks **checkout UI extensions** — custom blocks rendered inside Shopify's native checkout. Today, a customer answers a reading product's questions on the **product detail page** (a Liquid form posting `properties[Q1]`, `properties[Q2]`, ... as Shopify cart line-item properties). This plan moves that question form from the PDP into a checkout extension, while keeping Laravel as the sole authoring surface for which products participate and what their questions are.

The checkout extension itself is a **separate repository, out of scope here**. This repo's job is the backend contract it depends on: a way for admins to register which Shopify products get reading automation, a public API the extension calls to fetch question schema, and a small, deliberately minimal change to the existing purchase webhook so automation can be turned off per-product without code changes.

Full glossary: [Email Reading Automation domain](../domain/email-reading-automation/CONTEXT.md) (updated with this work's new terms: **Automation Enabled**, **Checkout-Registered**, **Reading Catalog Sync**, **Answer Capture Contract**). Architecture decisions with rationale: [ADR 0018](../adr/0018-reading-catalog-sync-on-demand-not-mirrored.md), [ADR 0019](../adr/0019-checkout-questions-api-public-unauthenticated.md), [ADR 0020](../adr/0020-two-independent-flags-plus-backfill-migration.md). Existing production flow this must not regress: [Email-Reading-Webhook-Automation.md](Email-Reading-Webhook-Automation.md).

### The core problem this solves

Three previously-conflated things need to become independent:

1. **How a product enters the registry** — today, a shopify_product_id is hand-typed into a seeder. Now, an admin picks it from a **collections → products dependent dropdown** (never types an ID), and Laravel re-fetches the authoritative data from Shopify server-side before saving.
2. **Whether checkout shows a question form for it** — a computed check (`is_active = true`, full stop — an empty `questions_schema` is still registered, just with nothing to render), independent of whether the post-purchase pipeline runs.
3. **Whether the post-purchase pipeline auto-emails it** — a new explicit flag (`is_automation_enabled`), independent of whether it's shown at checkout. A product can capture checkout answers while Scott still writes and sends that particular email by hand, exactly like before this automation existed.

---

## Non-Regression Guarantees (hard requirement)

Mirrors the rule already enforced for the Campaign flow:

- **Existing webhook route/controller untouched in shape**: `ShopifyReadingWebhookController::handle()` gets exactly **one** added condition to its existing product-match query (`->where('is_automation_enabled', true)`, see Critical Files). No new routes, no new controllers, no new tables for the purchase/delivery pipeline. `mapProperties()` / `EmailReadingDelivery::normalizeKey()` are **not modified** — the Answer Capture Contract (line-item property named by the schema's `key`, e.g. `properties[Q1]`) already matches what the PDP form does today, confirmed from its rendered markup.
- **`email_reading_deliveries` table untouched** — no new columns, no new statuses. A product with `is_automation_enabled = false` is skipped by the webhook exactly as if unmatched: no `EmailReadingDelivery` row is created for it (deliberately chosen over recording a "manual" status row — see ADR 0020's rejected alternatives).
- **One additive migration only** on `email_reading_products`: add `is_automation_enabled` (boolean, default `false`), **backfilled to `true`** for every currently-`is_active` row in the same migration (production-safety requirement — see ADR 0020). `questions_schema`'s new `type` key needs **no migration**: it's a JSON column, so missing `type` on existing rows is handled by a code-level default (`$question['type'] ?? 'text'`), not a data backfill.
- **`EmailReadingProductSeeder` untouched** — stays as local-dev convenience data, not the production registration path. Do not delete, rename, or modify it.
- **New route, new controller only** for the public checkout-facing API — does not touch any existing `routes/api_v1.php` product/collection routes.

---

## Architecture

```
Admin (Laravel, existing session-auth admin panel)
  ├─ open Reading Catalog Sync picker
  │    GET  admin.reading-products.sync.collections   → live Shopify Admin GraphQL: list collections
  │    GET  admin.reading-products.sync.products       → live Shopify Admin GraphQL: products in selected collection(s)
  ├─ check the specific products to register, submit
  │    POST admin.reading-products.sync.store
  │      → server re-fetches ONLY the submitted shopify_product_ids from Shopify
  │        (batch Admin GraphQL call, browser-supplied title/image never trusted)
  │      → EmailReadingProduct::updateOrCreate(['shopify_product_id' => ...], [
  │            'name' => ..., 'header_image' => ...,   // from Shopify, refreshed
  │            'is_active' => false,                    // untouched if row already existed
  │            'is_automation_enabled' => false,         // untouched if row already existed
  │        ])
  │      runs SYNCHRONOUSLY in the request — no queue job (same pattern as
  │      UnlistedProductController::sync(), which already does this for a
  │      much larger full-catalog crawl)
  └─ Edit screen (existing, extended): fill questions_schema (+ type per
     question), prompt_template, email fields → flip is_active / is_automation_enabled
     manually. Confirm-popup blocks accidental "Active" save with an empty
     questions_schema (client-side only — empty schema + active IS a valid
     final state per Q13, this is a mistake-guard, not a rule).

Checkout Extension (separate repo, NOT built here)
  Customer adds a reading product to cart
    → GET /api/v1/reading-products/{shopify_product_id}/questions   (public, unauth, rate-limited)
      200 → { registered: true, product: { shopify_product_id, name, slug,
              header_image, questions: [{key, label, type, required}] } }
      404 → { registered: false }   (row missing, OR is_active=false, OR
              questions_schema empty — all three look identical to the
              extension; it just renders nothing)
    → extension renders question fields, submits answers as cart line-item
      properties named by each question's `key` verbatim (properties[Q1],
      properties[Q2], ...) — same convention the PDP form already uses today,
      zero backend change needed to consume it.

Purchase (existing pipeline, ONE line changed)
  Shopify → POST /webhook/order-paid-reading (unchanged route/controller)
    → ShopifyReadingWebhookController::handle()
        $matched = EmailReadingProduct::active()
            ->where('is_automation_enabled', true)   // <-- the only new condition
            ->whereIn('shopify_product_id', $productIds)
            ->get()->keyBy('shopify_product_id');
    → everything downstream (mapProperties, EmailReadingDelivery::firstOrCreate,
      ProcessEmailReadingOrderJob, ...) is completely unchanged.
```

---

## Critical Files

### Migrations

`make_config_fields_nullable_on_email_reading_products_table` (discovered
necessary while implementing Ticket 03): `questions_schema`,
`prompt_template`, and `email_subject` were all `NOT NULL`. A sync-created
row (metadata only — `shopify_product_id`, `name`, an auto-derived `slug`)
would violate that immediately. Made nullable via raw SQL (`ALTER TABLE ...
MODIFY ... NULL`), since `doctrine/dbal` isn't an installed dependency and
`Blueprint::change()` requires it. `EmailReadingProductRequest`'s validation
is unaffected — an admin explicitly saving through the Edit/Create form still
must fill these in; this migration only unblocks the sync's own partial-data
insert.

`add_is_automation_enabled_to_email_reading_products_table`:

```php
Schema::table('email_reading_products', function (Blueprint $table) {
    $table->boolean('is_automation_enabled')->default(false)->after('is_active');
});

// Production-safety backfill — see ADR 0020. Every currently-active product
// is already live and auto-emailing today; without this it silently stops
// on deploy with no recovery path (a skipped line item never creates a
// Delivery row to catch up later).
DB::table('email_reading_products')
    ->where('is_active', true)
    ->update(['is_automation_enabled' => true]);
```

### Model (`app/Models/EmailReadingProduct.php`)

- Add `is_automation_enabled` to `$fillable` and `casts()`.
- Add `scopeAutomationEnabled($query)` mirroring the existing `scopeActive()`, for readability at the webhook call site.
- Add an accessor/helper (e.g. `isCheckoutRegistered(): bool`) encapsulating `is_active` alone — an empty `questions_schema` does not disqualify a product, it's a legitimate state — used by the new public controller, keeps the "what counts as registered" rule in exactly one place.

### GraphQL queries (`app/GraphQL/admin/`, new files, same directory convention as `admin/products/list_unlisted.graphql`)

- `admin/collections/list.graphql` — paginated `collections(first:, after:)` with `id`, `title`, `handle`.
- `admin/products/list_by_collection.graphql` — paginated `collection(id:).products(first:, after:)` with `id`, `title`, `featuredImage`, `status`.
- `admin/products/list_by_ids.graphql` — `nodes(ids: [ID!]!)` fragment on `Product`, for the submit-time authoritative re-fetch (batch, one call for all submitted IDs).

### Service (`app/Services/EmailReading/ReadingCatalogSyncService.php`, new)

Mirrors `UnlistedProductSyncService`'s shape, but browse-then-pick instead of full-crawl:

- `collections(): array` — live query, for the first dropdown.
- `productsForCollections(array $collectionIds): array` — live query, for the dependent dropdown.
- `syncSelected(array $shopifyProductIds): array{synced:int}` — batch re-fetch by ID, `updateOrCreate` per product **without** touching `is_active`/`is_automation_enabled`/`questions_schema`/`prompt_template` on an existing row (those are admin-authored, never overwritten by sync — same non-clobbering rule `CampaignProductController::syncProductDefaults()` already follows for `UnlistedProduct`).

### Controller additions (`app/Http/Controllers/Admin/EmailReadingProductController.php`, extended — not a new controller)

- `syncCollections()` — JSON, backs the first dropdown.
- `syncProducts(Request $request)` — JSON, `collection_ids[]` in, product list out.
- `syncStore(Request $request)` — `shopify_product_ids[]` in, runs `ReadingCatalogSyncService::syncSelected()` synchronously, redirect back with flash message (success/error), same pattern as `UnlistedProductController::sync()`.

### New public controller (`app/Http/Controllers/Api/V1/ReadingProductQuestionsController.php`, new)

`show(string $shopifyProductId)`:
- Look up `EmailReadingProduct::where('shopify_product_id', $shopifyProductId)->first()`.
- If missing, or `!isCheckoutRegistered()` → `404` with `{"registered": false}`.
- Else → `200` with `{"registered": true, "product": {shopify_product_id, name, slug, header_image, questions: [...]}}`, mapping `questions_schema` entries to `{key, label, required, type: $q['type'] ?? 'text'}`. **Never** include `prompt_template`, `email_subject`, `email_content`, `email_footer`, `email_view`, `model`, `max_tokens` — see ADR 0019.

### Request updates

`EmailReadingProductRequest` — add:
```php
'is_automation_enabled' => ['nullable', 'boolean'],
'questions_schema.*.type' => ['nullable', 'string', Rule::in(['text', 'textarea'])],
```
and in `prepareForValidation()`, default each schema row's `type` to `text` when absent, and cast `is_automation_enabled` the same way `is_active` is already cast.

New `EmailReadingProductSyncRequest` (or inline validation in the controller) for the picker submit: `shopify_product_ids` required array of integers.

### Admin view updates (existing Reading Products Edit blade — extended, not replaced)

- Add "Automation Enabled" checkbox next to the existing "Active" checkbox.
- Add a `type` `<select>` (Text / Long Text) per question slot row, alongside the existing key/label/required fields.
- Client-side JS: on submit, if `is_active` is checked and every question row is blank (or `questions_schema` is empty), show a confirm dialog ("No questions have been added for this product. Activate anyway?") before letting the form submit through. Does **not** block the save if confirmed — empty-schema-but-active is a legitimate final state, this is a mistake-guard only.
- New "Sync from Shopify" screen/modal: collections multi-select → dependent products checkbox list → submit. Reuses existing admin layout/components; no new base admin section per CLAUDE.md ("don't create new base folders without approval") — lives under the existing Email Readings → Reading Products navigation.

### Webhook controller change (`app/Http/Controllers/Webhook/ShopifyReadingWebhookController.php`)

One-line change to the existing `$matched` query — add `->where('is_automation_enabled', true)` to the `EmailReadingProduct::active()->whereIn(...)` chain. Nothing else in this file changes.

### Routes

`routes/admin.php` (extend existing Reading Products route group):
```php
Route::get('reading-products/sync/collections', [EmailReadingProductController::class, 'syncCollections'])
    ->name('admin.reading-products.sync.collections');
Route::get('reading-products/sync/products', [EmailReadingProductController::class, 'syncProducts'])
    ->name('admin.reading-products.sync.products');
Route::post('reading-products/sync', [EmailReadingProductController::class, 'syncStore'])
    ->name('admin.reading-products.sync.store');
```

`routes/api_v1.php` (new group):
```php
Route::get('reading-products/{shopify_product_id}/questions', [ReadingProductQuestionsController::class, 'show'])
    ->middleware('throttle:reading-checkout-questions')
    ->name('api.v1.reading-products.questions');
```

### Rate limiter (`app/Providers/AppServiceProvider.php`, alongside the existing `ai-*` limiters)

```php
RateLimiter::for('reading-checkout-questions', fn (Request $request) => [
    Limit::perMinute(60)->by($request->ip()),
]);
```
(Tune the number against real checkout traffic once the extension is live — 60/min/IP is a starting point, not a measured figure.)

### CORS

`config/cors.php` already covers `api/*` and (in its current dev config) `allowed_origins => ['*']`. Before production cutover, confirm `allowed_origins` is scoped to the actual checkout/extension origin(s) rather than staying wildcard, since this is now a genuinely public-internet-facing endpoint.

---

## API Contract (for the separate checkout extension repo to implement against)

**Request**: `GET https://{laravel-host}/api/v1/reading-products/7939025469614/questions`

**200 — registered, active, has questions:**
```json
{
  "registered": true,
  "product": {
    "shopify_product_id": 7939025469614,
    "name": "Future Two Question Email Reading",
    "slug": "future-two-question-email-reading",
    "header_image": "https://.../header.jpg",
    "questions": [
      { "key": "Q1", "label": "What area of your future would you like guidance on?...", "type": "textarea", "required": true },
      { "key": "Q2", "label": "What else would you like Scott to look at?...", "type": "textarea", "required": true }
    ]
  }
}
```

**200 — registered, active, deliberately no questions** (valid state, per Q13/Q14 — some readings need no personalization):
```json
{ "registered": true, "product": { "shopify_product_id": 8500000000000, "name": "...", "slug": "...", "header_image": "...", "questions": [] } }
```

**404 — unregistered (row missing) or paused (`is_active=false`)** (both indistinguishable to the extension, by design):
```json
{ "registered": false }
```

**Write-back contract**: extension must submit each answered question as a cart line-item property named by the schema's `key` field verbatim — `properties[Q1]`, `properties[Q2]`, etc. — matching the existing PDP form's convention exactly. No other property-naming scheme is supported by `mapProperties()`.

---

## Verification (manual, matching reading-flow convention)

1. Migration runs clean; `is_automation_enabled` is `true` for all 9 currently-seeded products, `false` on any freshly-synced product — check via `php artisan tinker`.
2. Reading Catalog Sync: pick a collection, pick a product not yet in `email_reading_products`, submit → row created with `is_active=false`, `is_automation_enabled=false`, real Shopify title/image (not whatever the browser had cached).
3. Re-run the picker for an already-registered product with a hand-edited `questions_schema` → confirm the sync does **not** clobber `questions_schema`/`prompt_template`/flags, only refreshes name/image.
4. Edit a product, leave `questions_schema` empty, check "Active", attempt save → confirm-popup appears; confirming still saves successfully.
5. `GET /api/v1/reading-products/{id}/questions` for: (a) a fully configured active product → 200 with questions; (b) an active product with empty schema → 200 with `questions: []`; (c) a paused (`is_active=false`) product → 404; (d) an unregistered ID → 404. Confirm (c) and (d) return byte-identical response shape.
6. **Regression check**: place a test order (via existing allowlisted test email, PDP form still live during transition) for a product with `is_automation_enabled=true` → confirm identical behavior to today (Delivery created, email sent, order fulfilled).
7. Flip an already-live product's `is_automation_enabled` to `false`, place another test order for it → confirm **no** `EmailReadingDelivery` row is created, no job dispatched, order left unfulfilled by this pipeline (exactly as if unmatched).
8. `vendor/bin/pint --dirty --format agent` before commit.

---

## Out of Scope (deliberately dropped from this phase)

- **The checkout extension itself** — separate repository, separate implementation effort. This plan only covers the backend contract it consumes.
- **24-hour delivery feature** — explicitly deferred to a future phase per the original request. No schema, config, or code placeholder added for it here.
- **The Shopify embedding app** for managing reading products from the Shopify admin side — separate future project. Nothing in this phase is built to anticipate its API needs beyond "the same admin CRUD this phase builds could plausibly be called by it later" — no speculative endpoints added now.
- **Pushing question schema to Shopify product metafields** — considered and explicitly deferred (see ADR 0019's "considered and rejected" reasoning is about auth, not this point — this is a separate possible hardening step: the checkout extension calling Laravel live, rather than reading a Shopify-native metafield, accepts a runtime dependency on Laravel's uptime during checkout in exchange for shipping now).
- **Recurring/scheduled catalog re-sync** — see ADR 0018. Metadata drift (title/image) is cosmetic and tolerated until an admin re-runs the picker.
- **Per-line-item Delivery tracking for `is_automation_enabled=false` products** — checkout-captured answers for a manually-handled product are not persisted anywhere in Laravel (Option B, confirmed) — they remain only on the Shopify order's line-item properties, visible in Shopify admin.

## Skills Active During Implementation

Per project CLAUDE.md triggers: `laravel-best-practices`, `laravel-specialist`, `php-pro`, `engineering:architecture` (already applied above), `engineering:testing-strategy` (test plan before coding starts), `caveman` (communication compression).

## Items Still Needed Before Coding Starts

- Confirm exact throttle figure for `reading-checkout-questions` once real checkout traffic patterns are known — 60/min/IP above is a starting placeholder, not a measured requirement.
- Confirm production `allowed_origins` for `config/cors.php` (currently wildcarded for dev) before the extension goes live against a production Laravel host.
- Confirm whether automated PHPUnit feature tests are expected for this flow, or whether it follows the existing reading-flow precedent (manual verification only, per project convention already established for that flow).
- Confirm admin-panel navigation placement for the new "Sync from Shopify" screen within the existing Email Readings section (see the in-progress admin panel redesign referenced in project docs before picking a UI pattern).
