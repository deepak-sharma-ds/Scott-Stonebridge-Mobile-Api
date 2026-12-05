# Bundle Funnels: Drafts, Variant Identity and Draft/Unlisted Products — Deployment Guide

Scope: the **funnel** flow of the Scott Bundles Shopify app (`/api/shopify-app/*`), the MAP prices page API and the
product pickers. The legacy Bundle flow (`BundleApiController`, `/admin/bundles/*`) is untouched.

Decisions: [ADR 0029](adr/0029-variant-id-primary-identity-sku-secondary.md),
[ADR 0030](adr/0030-draft-funnels-persist-per-step-for-never-published-funnels.md),
[domain glossary](domain/bundle-funnels/CONTEXT.md). Tickets: `.scratch/funnel-drafts-and-variant-identity/`.

---

## 1. What ships

| Area | Item |
|---|---|
| Migration | `2026_12_01_074047_add_variant_identity_to_bundle_map_prices_table` — drops the unique index on `bundle_map_prices.sku`, makes `sku` nullable, adds `variant_id` (unique), `product_id`, `label`, and a plain index on `sku` |
| Migration | `2026_12_01_074049_add_draft_step_to_funnels_table` — adds nullable `funnels.draft_step` |
| API (new) | `POST /api/shopify-app/funnels/draft`, `PUT /api/shopify-app/funnels/{funnel}/draft` (names `funnels.draft.store`, `funnels.draft.update`) |
| API (changed) | `/map-prices` (list, create, update, import) accept `variant_id` or `sku`; MAP rows return `variant_id`, `product_id`, `label`, nullable `sku`; the sample CSV has a `variant_id` column. `funnels` detail and list rows return `draft_step`. `DELETE /funnels/{id}` skips Shopify for a never-published draft |
| Behaviour | A variant with no SKU is a warning (was an error). `UNLISTED` products behave like `ACTIVE`; `DRAFT` products are allowed with a warning. The Online Store channel check is skipped only for `DRAFT` |
| Command (new) | `php artisan bundles:backfill-map-variants [--dry-run]` |
| Code | `MapPriceLookup`, `MapPriceCheck`, `MapPriceImporter`, `BundleMapPrice::saveEntry`, `FunnelService` (`prepare`, `saveDraft`), `FunnelDraftRequest`, `BundleCatalogService::variantsBySku` (now also returns `variant_id` and `product_id`) |
| Frontend | Needs the matching Shopify app build (see §6). The backend is backward compatible with the current build |

No new environment variables or config keys. Existing `BUNDLE_MAP_ENFORCE` and `BUNDLE_MAP_REQUIRE_ALL` keep their meaning and now also apply to SKU-less variants.

---

## 2. Before you deploy

- **Back up `bundle_map_prices` and `funnels`.**
- **Try the migrations on a MySQL copy of production first.** They have only been run on SQLite (the test database). The first one changes an existing column (`sku` to nullable), so check the result with `SHOW CREATE TABLE bundle_map_prices`.
- The MAP migration is quick but briefly locks `bundle_map_prices` (a small table). Deploy outside peak admin use if you can.
- Production must already have Shopify credentials for the store (`BUNDLE_*` settings); the backfill command and draft saves call the Shopify Admin API.

---

## 3. Deploy steps

1. Put the release on the server and install dependencies as usual (no new packages).
2. Run the migrations:
   ```bash
   php artisan migrate --force
   ```
   Expect two migrations to run. Existing MAP rows keep working: they stay SKU-only and the SKU fallback enforces them.
3. Clear and rebuild caches, then restart workers:
   ```bash
   php artisan optimize:clear
   php artisan config:cache && php artisan route:cache
   php artisan queue:restart
   ```
   (`route:cache` is needed to register the two new draft routes.)
4. **Backfill existing MAP rows** (optional but recommended; run the dry run first):
   ```bash
   php artisan bundles:backfill-map-variants --dry-run
   php artisan bundles:backfill-map-variants
   ```
   - It stamps the variant ID, product ID and label on SKU-only rows whose SKU matches exactly one Shopify variant. The SKU and MAP price are never changed.
   - It reports and leaves alone: SKUs shared by several variants, SKUs not found (or archived) in Shopify, and variants that already have their own MAP row. Those rows keep working through the SKU fallback.
   - Safe to re-run. If Shopify can't be reached it stops and changes nothing.
5. Deploy the matching Shopify app frontend build (§6), when it is ready.

---

## 4. Smoke test (≈10 minutes, in a dev store or on production with a throwaway funnel)

1. `php artisan migrate:status` shows both migrations as `Ran`; `php artisan route:list --path=funnels/draft` lists the two routes.
2. **Draft save:** `POST /api/shopify-app/funnels/draft` with `{"name":"Test","trigger":{"all":true},"draft_step":2}` (session-token auth, via the app) returns `200`, `data.published: false`, `data.status: "inactive"`, `data.draft_step: 2`. No Shopify discount is created.
3. `PUT .../funnels/{id}/draft` with an `items` array of real variant GIDs saves snapshots; a bogus variant GID returns `422`; the funnel appears in the funnels list as a draft.
4. `PUT .../draft` on an already published funnel returns `422` and changes nothing.
5. Delete a draft: succeeds without any Shopify call.
6. **SKU-less product:** add a variant with no SKU to a funnel preview (`POST /funnels/preview`): response has a "has no SKU" **warning** and no error for it.
7. **Draft / unlisted products** (need a dev store; **not yet verified**): preview a funnel with an unlisted product (no status warning) and a draft product (draft warning, no error). Confirm the Admin API returns `UNLISTED` (not `ACTIVE`) for the unlisted one, and that activating a funnel containing draft/unlisted variants succeeds in Shopify (`discountAutomaticAppCreate` / `discountAutomaticBasicCreate`).
8. **MAP by variant:** `POST /map-prices` with `{"variant_id":"…","map_price":…}` for a SKU-less variant returns the row with `sku: null` and a `label`; a funnel preview using that variant is blocked when the discounted price is below the MAP. A CSV with `sku`, `variant_id`, `map_price` columns imports both kinds of rows.
9. `php artisan bundles:backfill-map-variants --dry-run` prints a result table and exits `0`.

Automated checks to run before releasing:

```bash
php artisan test --compact tests/Feature/ShopifyApp
```

Expected: all pass (71 tests at the time of writing). The full suite has failures in unrelated areas (for example `ProfileTest`, email-reading image tests); none involve this change, but they were not compared against a clean tree.

---

## 5. Rollback

- **Code only:** redeploy the previous release and `php artisan queue:restart`. The new columns are nullable and harmless to the old code, **except** that old code expects `bundle_map_prices.sku` to be unique and non-null; avoid creating variant-only MAP rows (SKU null) after deploy if you may roll back, or delete them first.
- **Schema rollback** (`php artisan migrate:rollback --step=2`) is only safe if no MAP row has a null `sku` and no SKU appears twice. Check first:
  ```sql
  SELECT COUNT(*) FROM bundle_map_prices WHERE sku IS NULL;
  SELECT sku, COUNT(*) c FROM bundle_map_prices GROUP BY sku HAVING c > 1;
  ```
  Delete or fix those rows before rolling back, otherwise restoring the NOT NULL and unique constraint on `sku` fails. Rolling back drops `variant_id`, `product_id`, `label` (the data is lost) and `funnels.draft_step`.
- Existing drafts are ordinary inactive funnels; they remain and are harmless if the frontend is rolled back (the old UI shows them as inactive).

---

## 6. Frontend (Shopify app) coordination

The Shopify app build is copied into `public/shopify-app-build` from the other repo. The backend works with the current build (nothing was removed or renamed), but the three client requests are only visible to users once the new frontend is deployed:

- Product pickers must allow draft and unlisted products (they currently appear to exclude drafts).
- The wizard must call the draft endpoints on Next.
- The MAP prices page needs a variant picker and the `variant_id` CSV column help text.

The prompt for that work is `.scratch/funnel-drafts-and-variant-identity/frontend-handoff-prompt.md`. Until the new build ships: drafts are never created by the UI, draft products can't be picked, and MAP prices for SKU-less products can only be set through the API or CSV with `variant_id`.

Open items for the frontend repo / storefront theme extension (not verified): how the storefront widget behaves with a draft offer product (it can't be bought; it should hide or show unavailable without breaking the page), and that an unlisted product loads by handle and can be added to the cart.

---

## 7. Operational notes

- **Draft accumulation:** abandoned drafts are not deleted automatically (by design). Delete them in the app; an empty-draft cleanup command is a possible follow-up.
- **Stale labels:** the MAP `label` is stored when the row is saved or backfilled and can go stale if the product is renamed in Shopify. It is display-only.
- **Legacy admin MAP page** (route `admin.bundles.map-prices.index`) still saves by SKU only. After the backfill, saving a SKU there updates the row for that SKU, which may now carry a variant ID.
- **Shopify outages:** a draft save that includes items fails with `502` (nothing stored) if Shopify is unreachable, by design, so snapshots are always complete.
- **Troubleshooting:** a `422` from `PUT .../draft` means the funnel has been published (reload it) or a variant no longer exists; a `503` on a MAP save means Shopify was unreachable and nothing was saved; "Another MAP entry already uses this variant/SKU" means a row for that variant or SKU already exists.
