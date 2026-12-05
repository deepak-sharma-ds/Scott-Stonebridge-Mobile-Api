# Variant ID Is the Primary Identity, SKU the Fallback

Status: accepted

## Context
Bundle funnels identify offer products and MAP prices by SKU in several places: funnel validation rejects a variant with no SKU, `bundle_map_prices` is unique on `sku`, and the MAP page, the CSV import and `MapPriceCheck` all look variants up by SKU. Funnel items already store the Shopify `product_id` and `variant_id`, and the cart, the discount function and the storefront config already work on variant IDs. Scott's client wants products without a SKU to work, with the Shopify ID as the main identifier and SKU as a secondary one.

## Decision
1. **The Shopify variant ID is the primary identity**, stored together with the product ID. A funnel item is a variant, and a product can have variants with different prices (and different MAP), so a product-level key would be wrong.
2. **SKU is the secondary identity and nothing of the SKU flow is removed.**
3. **MAP prices** (`bundle_map_prices`) get nullable `variant_id`, `product_id` and `label`; `sku` becomes nullable. Lookup order is the variant ID, then the SKU. One row per variant ID; one SKU-only row per SKU, enforced in the application.
4. **A variant with no SKU is a warning in funnel validation**, not an error. The "no MAP price on file" warning (or the `require_all_skus` error) applies to it like any other variant.
5. **MAP entry** works by picking a variant or by typing a SKU. The CSV accepts an optional `variant_id` column next to `sku`; the variant ID wins when both are present. A SKU that resolves to exactly one variant also gets that variant stamped on its row; a SKU shared by several variants is left as a SKU row that applies to all of them.
6. **Existing rows are upgraded by an explicit backfill command** (`bundles:backfill-map-variants --dry-run`), not by a migration that calls Shopify. It stamps only unambiguous matches, reports the rest, and skips a variant that already has its own row. Until it runs, the SKU fallback keeps existing MAP enforcement working.
7. **Implementation notes.** The lookup is `MapPriceLookup` (variant row first, then a SKU-only row, SKU compared case-insensitively). A SKU-only row never applies to a variant that has a row of its own. Creating a MAP entry for a variant that already has one is rejected; creating by SKU stays an upsert, as before. The legacy admin MAP page still saves by SKU alone.

## Considered Options
- **Key MAP strictly by product ID:** rejected, because variants of one product (for example different strengths) would share one MAP.
- **Composite product ID plus variant ID key:** rejected as redundant, since a variant ID is already globally unique.
- **Hard migration at deploy time:** rejected, because it makes a schema migration depend on Shopify being reachable.
- **Silently drop the SKU requirement with no warning:** rejected, because the warehouse fulfils by SKU and Scott should see when one is missing.
- **Also changing the legacy Bundle flow:** rejected as out of scope; it keeps its SKU requirement.

## Consequences
- SKU-less products can be used in funnels and can carry their own MAP.
- Two identities exist for MAP rows until the backfill has run, and a few SKUs shared by several variants stay SKU-level on purpose.
- Display names on MAP rows come from a stored `label`, which can go stale if the product is renamed in Shopify.
- The MAP page and CSV change in the frontend repo too (variant picker, `variant_id` column).
