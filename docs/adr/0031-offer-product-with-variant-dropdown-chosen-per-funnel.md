# Offer Product With a Variant Dropdown, Chosen Per Funnel

Status: accepted

## Context
A funnel offer line was one variant, so a product with several selected variants showed as several lines and the discount needed all of them in the cart. The client wants each product shown once, with a dropdown of the variants the merchant selected, so the shopper adds one variant of each product. Live funnels already depend on the old behaviour, and the discount runs in a Shopify Function (other repo) that needs the same model.

## Decision
1. **An Offer Product is a Shopify product with the Offer Items (variants) selected for it; the shopper picks exactly one.** A product is at most one Offer Product per funnel. `funnel_items` stays one row per variant, grouped by `product_id`. Settings (bundle quantity, max quantity, discount) stay per Offer Item.
2. **`settings.variant_selection` is `dropdown` or `separate`, chosen per funnel.** `separate` is today's behaviour (one line per variant, all required). Existing funnels are backfilled to `separate`; the merchant can switch a funnel either way and it is regrouped on save. The data is the same in both modes.
3. **The backend always emits an `offer_products` list**, with one single-variant entry per variant in `separate` mode, next to the existing flat `items`. The widget and the Function need one code path, and builds that read `items` keep working for `separate` funnels.
4. **Discount rule in `dropdown` mode (Function):** the bundle is complete when every Offer Product has a cart line of one of its Offer Items at that item's bundle quantity. Per Offer Product only one line is discounted: the line carrying this funnel's `_zb_funnel` property, otherwise the first matching line in cart order.
5. **`dropdown` needs the `function` discount mode.** The `native` mode cannot tell a complete bundle, so in `native` mode the funnel is `separate` only.
6. **A bundle needs at least 2 different Offer Products.** Quantity and extra variants of one product do not count. This replaces the old "2 items in total" rule in both modes and runs on save and on activate or resume.
7. **Limits** are config values: `BUNDLE_FUNNEL_MAX_PRODUCTS` (default 20) and `BUNDLE_FUNNEL_MAX_ITEMS` (default 100).
8. **Sold-out variants are handled per variant.** They leave the dropdown (hide setting on) or show disabled (off); an Offer Product with no available variant hides the bundle or shows it as unavailable. The webhook keeps flagging `needs_review` per variant and never edits a funnel.

## Considered Options
- **Convert every funnel to the dropdown at deploy:** rejected, because live funnels would change what they discount overnight.
- **A new table or JSON column for Offer Products:** rejected, because per-variant settings already fit `funnel_items` and grouping by product is enough.
- **A manual grouping key (same product on two lines):** rejected, no real case needs it.
- **Discount every matching line, or only lines with `_zb_funnel`:** rejected; the first rewards extras bought outside the bundle, the second breaks hand-built bundles.
- **Support `dropdown` on the `native` discount mode:** rejected, because it would give bundle prices for incomplete bundles.
- **Per-Offer-Product max quantity:** rejected, because it conflicts with per-variant settings; a product-wide cap would be a separate feature.

## Consequences
- Merchants set values on the product once, variants inherit them, and a variant edited by hand keeps its value (UI behaviour; the backend stores resolved values per variant).
- A funnel that breaks the new "2 different products" rule can't be saved or resumed until it is fixed; running funnels are not re-checked.
- Funnels that never stored `variant_selection` would read as `dropdown`, so the backfill must run with the migration, before any resync.
- The widget, the Function and the admin app change in the other repo; a `dropdown` funnel misbehaves on old builds, so new funnels default to `separate` until those builds ship (`BUNDLE_FUNNEL_VARIANT_SELECTION`).
- The widget must tolerate a variant Shopify no longer returns.
