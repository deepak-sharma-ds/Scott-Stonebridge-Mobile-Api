# Bundle Funnels: Variant Dropdown (Offer Products) — Deployment Guide

Scope: the **funnel** flow of the Scott Bundles Shopify app (`/api/shopify-app/*`), the storefront config and the
bundle Discount Function config it publishes. The legacy Bundle flow (`BundleApiController`, `/admin/bundles/*`) is untouched.

Decisions: [ADR 0031](adr/0031-offer-product-with-variant-dropdown-chosen-per-funnel.md),
[domain glossary](domain/bundle-funnels/CONTEXT.md) (Offer Product, Default Offer Item, Variant Selection).
Tickets: `.scratch/funnel-variant-dropdown/`.

---

## 1. What ships

| Area | Item |
|---|---|
| Migration | `2026_12_03_065632_add_is_default_to_funnel_items_table` — adds `funnel_items.is_default` (boolean, default false) |
| Setting | `settings.variant_selection` per funnel: `dropdown` (one line per product with a variant dropdown) or `separate` (one line per variant, today's behaviour) |
| Config / env | `BUNDLE_FUNNEL_MAX_PRODUCTS` (20), `BUNDLE_FUNNEL_MAX_ITEMS` (100), `BUNDLE_FUNNEL_VARIANT_SELECTION` (`separate`) in `config/bundles.php` |
| Validation | A bundle needs at least 2 **different products** (replaces "2 items in total", both modes); limits; `dropdown` needs `BUNDLE_DISCOUNT_MODE=function`; totals and stock use each product's default variant; stock warnings per product |
| API (additive) | Funnel detail, draft and preview responses: `offer_products[]` and `is_default` per item; `items_count` counts products; request accepts `items.*.is_default` and `settings.variant_selection`; `GET /funnels/defaults` returns the setting, `capabilities.variant_dropdown` (true whenever `BUNDLE_DISCOUNT_MODE=function`) and the `variant_label` text |
| Storefront config | `zymox_funnels.config` is now `v: 2` with `settings.variant_selection` and `offer_products[]`; the flat `items` are unchanged |
| Function config | `zymox_funnels.function-config` gains `mode` and `offer_products[]`; `items` unchanged |
| Webhook | Review reasons for a dropdown product say whether other variants remain; funnels are never edited |
| Command (new) | `php artisan funnels:backfill-variant-selection [--dry-run]` |
| Frontend | Needs the matching Shopify app admin build, storefront widget and Discount Function (see §6). The backend is backward compatible with the current builds |

---

## 2. Before you deploy

- **Back up `funnels` and `funnel_items`.**
- **Try the migration on a MySQL copy of production first.** It has only been run on SQLite (the test database). It is a plain additive boolean column, so the risk is low.
- The backfill resyncs every active funnel (it deletes and recreates each funnel's Shopify discount and republishes the storefront config). Run it outside peak hours. Production needs the usual Shopify credentials (`BUNDLE_*`).
- Confirm `BUNDLE_FUNNEL_VARIANT_SELECTION` is **`separate`** (or unset) in production `.env` for now.
- Confirm `BUNDLE_DISCOUNT_MODE` in production. The dropdown only works with `function` (the default); in `native` mode `dropdown` is refused and new funnels are always `separate`.

---

## 3. Deploy steps

Order matters: backend, then backfill, then the frontend builds, then flip the default.

1. Put the release on the server and install dependencies as usual (no new packages).
2. Run the migration:
   ```bash
   php artisan migrate --force
   ```
3. Clear and rebuild caches, then restart workers:
   ```bash
   php artisan optimize:clear
   php artisan config:cache && php artisan route:cache
   php artisan queue:restart
   ```
4. **Backfill existing funnels** to `separate` (dry run first):
   ```bash
   php artisan funnels:backfill-variant-selection --dry-run
   php artisan funnels:backfill-variant-selection
   ```
   - It writes `variant_selection: separate` into every funnel with no stored value (drafts and paused ones too, not deleted ones) and resyncs the active ones.
   - Funnels that already have a value are never touched, so it is safe to run again.
   - A failed resync is listed per funnel and does not stop the rest; if Shopify can't be reached the remaining resyncs are skipped. The setting is saved either way; retry with `php artisan funnels:resync`.
   **4a. Move funnels still on the old default design to the Scott design** (ticket 08, full steps in [Funnel-Scott-Design-Migration.md](Funnel-Scott-Design-Migration.md)). Back up `funnels`, then:
   ```bash
   php artisan funnels:apply-scott-design                  # dry run: read the table
   php artisan funnels:apply-scott-design --apply --shop=<one shop>   # try one shop, check its storefront
   php artisan funnels:apply-scott-design --apply          # the rest; republishes the storefront config once
   ```
   Customised funnels are skipped and keep their design. Run it right after deploying, before merchants open old funnels.
5. Deploy the matching frontend builds (§6): the admin app, the storefront widget (theme app extension) and the Discount Function (`npm run deploy` in the Shopify app repo).
6. When all three are live and checked on a test funnel, set `BUNDLE_FUNNEL_VARIANT_SELECTION=dropdown` so **new** funnels default to the dropdown, then `php artisan config:cache`. Existing funnels stay `separate` until a merchant switches them.

---

## 4. Smoke test (≈15 minutes, in a dev store or on production with a throwaway funnel)

1. `php artisan migrate:status` shows the migration as `Ran`; `php artisan list | grep backfill-variant` shows the command.
2. `GET /api/shopify-app/funnels/defaults` returns `settings.variant_selection` (`separate` until step 6 of §3), `capabilities.variant_dropdown` (`true` in function mode, even while the setting is `separate`) and `translations.variant_label`.
3. `GET /api/shopify-app/funnels/{id}` of an existing funnel returns `settings.variant_selection: "separate"`, `offer_products` with one single-variant entry per item, and `is_default` on each item.
4. `POST /api/shopify-app/funnels/preview` with `settings.variant_selection: "dropdown"`, two variants of one product plus one other product: no errors, totals built from the default variant, `offer_products` has 2 entries. The same call with only the two variants of one product returns "A bundle needs at least 2 different products…".
5. Save and activate a throwaway `dropdown` funnel. In the Shopify admin check the funnel's discount exists; in the app metafield `zymox_funnels.config` check `v: 2` and `offer_products` (with the variants and `default_variant_id`); in the discount's `function-config` metafield check `mode: "dropdown"` and `offer_products`.
6. Switch that funnel to `separate` and save: `offer_products` has one entry per variant and `mode` is `separate`. Switch back: regrouped, default kept.
7. **Storefront (needs the new widget and Function builds):** the product page shows one line per product with a dropdown of exactly the selected variants; changing it updates the price; "Add bundle to cart" adds one line per product; checkout shows the bundle discount only when every product is in the cart; a sold-out variant leaves the dropdown (or shows disabled when "Hide out of stock" is off).
8. In Shopify, delete a variant of a dropdown product: the funnel gets `needs_review` with a reason naming the variant and saying the others remain, and keeps working.

Automated checks to run before releasing:

```bash
php artisan test --compact tests/Feature/ShopifyApp
```

Expected: all pass (158 tests at the time of writing). The full suite has failures in unrelated areas; this change was not compared against a clean tree.

---

## 5. Rollback

- **Code only:** redeploy the previous release and `php artisan queue:restart`. The new column is nullable-safe (default false) and the extra settings key is ignored by the old code.
- **Before rolling back code, switch any `dropdown` funnels to `separate`** (old code and the old Function treat every stored variant as required, which is wrong for a dropdown funnel). In the app, open each funnel and set it to separate lines, or in MySQL:
  ```sql
  UPDATE funnels SET settings = JSON_SET(settings, '$.variant_selection', 'separate') WHERE JSON_UNQUOTE(JSON_EXTRACT(settings, '$.variant_selection')) = 'dropdown';
  ```
  then `php artisan funnels:resync` to republish them.
- **Schema rollback:** `php artisan migrate:rollback --step=1` drops `funnel_items.is_default` (the default choices are lost; nothing else is affected).
- To stop merchants creating dropdown funnels without rolling back, keep or set `BUNDLE_FUNNEL_VARIANT_SELECTION=separate` and run `php artisan config:cache`. This only changes the default for new funnels; it does not convert existing ones.

---

## 6. Frontend (Shopify app repo) coordination

The admin app build is copied into `public/shopify-app-build` from the other repo; the storefront widget (theme app extension) and the Discount Function (`extensions/bundle-discount`) also live there. The backend works with the current builds (nothing was removed or renamed), but the dropdown is only visible to merchants and shoppers once all three are deployed. The prompt for that work is `.scratch/funnel-variant-dropdown/frontend-handoff-prompt.md`.

Until the new builds ship: keep `BUNDLE_FUNNEL_VARIANT_SELECTION=separate`. A funnel saved as `dropdown` on the old builds would show every variant as its own line and the old Function would require all of them in the cart.

---

## 7. Operational notes

- **Limits:** `BUNDLE_FUNNEL_MAX_PRODUCTS` and `BUNDLE_FUNNEL_MAX_ITEMS` are read from the config, so run `php artisan config:cache` and `queue:restart` after changing them. Every variant adds about 250 bytes to the Function's config (it lists each variant twice, in `items` and `offer_products`), and Shopify does not pass a config metafield over 10,000 bytes to the Function, so the bundle discount would silently never apply. That is roughly 29 variants, well under the default 100-variant limit. The backend therefore refuses to save or resume a funnel whose Function config is over `BUNDLE_FUNNEL_FUNCTION_CONFIG_MAX_BYTES` (default 10000; ticket 09), the preview reports `function_config_bytes`, and a sync of an oversize legacy funnel fails with a clear message and keeps the live discount. Confirm the 10,000-byte limit in the Shopify docs before raising that key, and lower `BUNDLE_FUNNEL_MAX_ITEMS` if merchants should be stopped earlier than the size message.
- **Two different products:** a funnel that breaks the new rule (for example one product with several variants) can't be saved or resumed until it is fixed. A running funnel is not re-checked, but pausing it and resuming will fail until it is edited.
- **Existing funnels** only change behaviour when a merchant switches them to `dropdown`; switching either way regroups the items and keeps each variant's own quantity, discount and default.
- **Discount rule in the dropdown:** the bundle is complete when every product has one of its variants in the cart at that variant's bundle quantity; only one line per product gets the discount (the one carrying the funnel's `_zb_funnel` property, otherwise the first match). This is implemented in the Function (other repo).
- **Webhooks never edit a funnel.** After a Shopify change the funnel is flagged for review; remove deleted variants in the app.
- **Troubleshooting:** "Showing variants in a dropdown needs the function discount mode" means `BUNDLE_DISCOUNT_MODE` is not `function`; "only one variant can be the default" means two variants of one product were flagged as default; a funnel that reads `dropdown` right after deploy means the backfill has not run (run it, then `funnels:resync`).
