# Bundle Funnels

The "Scott Bundles" Shopify app: an embedded React and Polaris app (built in another repo, copied into `public/shopify-app-build`) backed by this Laravel API under `/api/shopify-app/*`. A merchant builds **Funnels**: when a shopper meets a trigger, the storefront shows an offer of products sold together at a discount, applied at checkout by a Shopify discount. Independent of the email pipelines, the AI Chatbot and Appointment Booking; it shares only the Shopify store.

The older "Bundle" flow (a parent product with components, `BundleApiController`, `/admin/bundles/*`) is a legacy sibling. It is out of scope here and keeps its own SKU rules.

## Language

**Funnel** (`funnels`):
One configured offer: a Trigger, a set of Offer Products (each made of Offer Items) with discounts, placements, behaviour settings, design and texts. Soft-deleted. Active funnels are published to the storefront as an app-owned metafield and get a Shopify automatic discount.
_Avoid_: Bundle (that is the legacy parent-product flow), Campaign

**Offer Item** (`funnel_items`):
One variant sold in a Funnel, with its quantity, optional max quantity and discount (percentage, fixed or none). Holds a snapshot of the variant's title, price, SKU, image and handle taken when it was saved.
_Avoid_: Component (legacy Bundle term), Product line

**Offer Product**:
One line of a Funnel's offer: a Shopify product together with the Offer Items (variants) the merchant selected for it. A shopper picks exactly one of its Offer Items. A product is at most one Offer Product per Funnel; its Offer Items are grouped by product.
_Avoid_: Slot, Product line, Bundle line

**Default Offer Item** (`funnel_items.is_default`):
The Offer Item of an Offer Product that is preselected for the shopper, and that sets the Offer Product's starting price and the Funnel's totals. Chosen by the merchant; when none is chosen it is the first Offer Item. Never a sold-out one on the storefront: the first available Offer Item is preselected instead.

**Variant Selection** (`settings.variant_selection`):
How a Funnel shows an Offer Product's Offer Items: `dropdown` (one line per product, the shopper picks a variant) or `separate` (one line per variant, all required). New Funnels use `dropdown`; Funnels that existed before the dropdown change stay `separate` until the merchant switches them.

**Trigger**:
When a Funnel's offer appears: all products, a minimum cart value, chosen products, collections or tags. Trigger products are product pages, not Offer Items.

**Draft Funnel**:
A Funnel that has never been published (`published_at` is null) and is `inactive`. Saved per step in the wizard, never synced to Shopify, deletable locally. Once it has been published it is Active or Paused, never a Draft again. See [ADR 0030](../../adr/0030-draft-funnels-persist-per-step-for-never-published-funnels.md).
_Avoid_: Unsaved funnel, Working copy

**Draft Step** (`draft_step`):
The furthest wizard step (1 Trigger, 2 Offer, 3 Summary) a Draft Funnel reached, so it reopens in the right place. Never goes down; cleared when the funnel is first published.

**Primary Identity**:
The Shopify variant ID (with its product ID) of an Offer Item or MAP row. See [ADR 0029](../../adr/0029-variant-id-primary-identity-sku-secondary.md).

**Secondary Identity**:
The SKU. Used when no variant-ID match exists, and still required by the warehouse; a missing SKU is a warning, not an error.
_Avoid_: Primary key, Product code

**MAP Price** (`bundle_map_prices`):
The lowest price allowed after the bundle discount, per variant (or per SKU for rows with no variant ID). Looked up by variant ID first, then SKU (`MapPriceLookup`); old SKU-only rows are upgraded with `bundles:backfill-map-variants`. Enforced by `bundles.map.enforce`; missing prices warn or block per `bundles.map.require_all_skus`.
_Avoid_: Minimum price, Floor (used only for the legacy bundle `map_floor`)

**Eligible Product Status**:
`ACTIVE` and `UNLISTED` behave the same in a Funnel. `DRAFT` is allowed with a warning (customers can't buy it until it is live). `ARCHIVED` is excluded in the pickers.

**Sync / Resync**:
Pushing a Funnel's discount and the storefront config to Shopify (`FunnelSyncService`), logged in `bundle_sync_logs`. Drafts are never synced.

**Needs Review**:
A flag set by the products webhook when an Offer Item's product is deleted, its variant removed or its price changed.

**Attribution**:
Orders are attributed to a Funnel through the hidden `_zb_funnel` line-item property; storefront events arrive through the app proxy. Daily counters live in `funnel_stats`, attributed orders in `funnel_orders`.
