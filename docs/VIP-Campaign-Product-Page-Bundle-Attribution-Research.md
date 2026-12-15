# VIP Campaign - Product Page Landing + Bundle Offers: Attribution Research

Research date: 2026-11-17. Scope: replace the "cart permalink straight to checkout" VIP campaign link with a link to the Shopify product detail page (PDP), so the customer can take either a bundle offer or the single product, while the existing campaign order flow (webhook -> attribution -> delivery -> fulfilment) keeps working.

Evidence policy: every external claim cites shopify.dev, help.shopify.com, or the Shopify developer changelog. Anything not confirmed at one of those is marked **(unverified)**. Shopify developer-community forum threads were used only as leads and are labelled as such. No code was changed; this is a read-only research note.

---

## 1. TL;DR and recommendation

**The problem.** The current link is a legacy cart permalink carrying a hidden line-item property `_campaign_key`. It goes straight to checkout, so the customer never sees the PDP and cannot choose a bundle offer.

**Recommended approach: PDP link + theme-side capture + cart attribute (primary) with line-item property (secondary), resolved by the middleware in a strict priority order, still fail-safe.**

1. Email link goes to `https://{store}/products/{handle}?variant={id}&vip_campaign={campaign_key}` (plus normal UTM params for reporting).
2. A small storefront script (theme app embed or theme snippet) captures `vip_campaign` on landing, stores it (localStorage + first-party cookie, with a TTL), and writes it to the **cart as a cart attribute** (`/cart/update.js`). On the plain single-product add-to-cart it also adds the hidden line-item property `_campaign_key` (`/cart/add.js` `properties`).
3. Customer adds the bundle or the single product and checks out. Cart attributes and line-item properties flow to the order.
4. The existing `orders/paid` campaign webhook resolves the campaign in this order: (a) line-item `_campaign_key` (exact, today's behaviour) -> (b) order-level cart attribute, accepted only when it is unambiguous for that product -> (c) otherwise the existing fail-safe (failed delivery, admin notified, never fulfilled, never guessed). `landing_site` / `customerJourneySummary` / discount code are NOT used to auto-attribute; at most they are shown to the admin as a hint during the manual repair of ADR 0005.
5. The middleware's webhook handler must also become bundle-aware (bundle components are separate order lines, grouped via `sales_line_item_group_id` / `line_item_groups`).

**Why not just keep line-item properties?** A bundle add-to-cart is performed by the bundle app / Shopify's bundle machinery, not by our product form, so our `properties[_campaign_key]` is not guaranteed to reach the bundle line or its component lines (whether properties propagate to components is **unverified**; Shopify's docs do not say). A cart attribute is independent of how the lines get into the cart, which is why it is the better primary carrier for the bundle path.

**Why not just UTM / landing_site?** Shopify's own docs deprecate or weaken those signals (section 5.3). They are fine for reporting, not for a fail-safe authorization key.

**Biggest dependencies/unknowns:** which bundle app Scott uses (fixed/multipack vs mix-and-match), his Shopify plan (custom-app Functions need Plus), and whether the campaign link must also auto-apply a discount. See section 9.

---

## 2. Current flow (as implemented)

| Step | What happens | Where |
|---|---|---|
| Link build | One link per (campaign, product). Returns `null` if the pairing has no `shopify_variant_id` or the campaign has no `campaign_key`. | `app/Services/CampaignEmail/CampaignLinkGenerator.php:26-43` |
| Payload | `properties = rawurlencode(base64_encode(json_encode(['_campaign_key' => $campaignKey])))` | `CampaignLinkGenerator.php:38` |
| URL | `https://{shopify.store_domain}/cart/{variant_id}:{qty}?properties={...}` -> cart permalink, lands on checkout | `CampaignLinkGenerator.php:42` |
| Admin use | Admin copies generated links into the Klaviyo email | `app/Http/Controllers/Admin/MarketingCampaignController.php:17,55` (`$this->linkGenerator->generate($campaignProduct)`), views in `resources/views/admin/marketing_campaigns/` |
| Test | Asserts URL prefix and base64 JSON decode | `tests/Unit/Services/CampaignEmail/CampaignLinkGeneratorTest.php:26-48` |
| Webhook routes | `order-paid-campaign`, `order-updated-campaign`, `order-cancelled-campaign`, each behind `shopify.hmac:campaign_email` | `routes/webhook.php:46-56` |
| HMAC | Optional per namespace (`campaign_email.hmac_enabled`, default false); verifies `X-Shopify-Hmac-Sha256` against raw body using `campaign_email.shopify_webhook_secret` | `app/Http/Middleware/VerifyShopifyWebhookHmac.php:20-55` |
| Intake | Controller delegates to `WebhookInbox::receive(..., 'campaign.paid', 'orders/paid')` (store event, queue processing; dedup via `X-Shopify-Webhook-Id`) | `app/Http/Controllers/Webhook/Campaign/CampaignPaidWebhookController.php`, `app/Services/Shopify/Webhooks/WebhookInbox.php:25-40` |
| Paid handler | Loops `line_items`; matches `product_id` to `CampaignProduct`; requires the product to be vip-tagged (`UnlistedProduct.is_vip`) and not also an automation-enabled Reading Product; then resolves the pairing | `app/Services/CampaignEmail/Webhooks/CampaignOrderPaidHandler.php:126-145` |
| Attribution | `resolvePairing()` scans `$line['properties']` for name `_campaign_key`; then: missing -> fail; unknown key -> fail; campaign not `active` -> fail; no CampaignProduct for that (campaign, product) -> fail; no Campaign Response -> fail (pairing kept) | `CampaignOrderPaidHandler.php:213-244` |
| Failure | `CampaignDelivery` created `failed` with `error_message`, `NotifyCampaignFailureJob` dispatched; never retried, never fulfilled | `CampaignOrderPaidHandler.php:147-171` |
| Success | `CampaignDelivery` created `pending`, keyed by `shopify_line_item_id`, `scheduled_at` shared per order | `CampaignOrderPaidHandler.php:173-190` |
| Updated | Same-day-upgrade pulls forward unsent deliveries; throws (inbox retries) if paid not processed yet | `app/Services/CampaignEmail/Webhooks/CampaignOrderUpdatedHandler.php:34-100` |
| Cancelled/refunded | Cancels unsent deliveries for order / refunded line item ids | `CampaignOrderCancelledHandler.php:31-51,98` |
| Fulfilment | After the email is sent, `CampaignDeliveryLifecycle::markSent` / `markSentManually` queue Shopify fulfilment | `app/Services/CampaignEmail/CampaignDeliveryLifecycle.php:285-390` |

**Governing decisions:** ADR 0001 (flow isolated from reading flow), ADR 0002 (attribution via hidden line-item property, fail-safe, one link per product because permalink properties attach only to the first product; cart attributes rejected because they are order-wide), ADR 0005 (admin can manually re-pair a failed delivery; the system itself never guesses or retries). Domain terms in `docs/domain/campaign-email-automation/CONTEXT.md` ("Campaign Key", "Attribution Failure").

**Where attribution can fail today (all by design -> fail-safe):**
1. `_campaign_key` missing from the line (customer edited cart, theme stripped it, other cart path).
2. Unknown key (typo, campaign deleted) or campaign not `active`.
3. Key valid but no `CampaignProduct` for that (campaign, product).
4. No Campaign Response generated before send.
5. Product not vip-tagged in the local snapshot, or ambiguous Reading/Campaign registration.
6. Admin put several products in one permalink (only the first gets properties; ADR 0002).

**Why it breaks for bundles (new):** The handler's unit of work is the order `line_items[]` entry keyed by `product_id`. With Shopify bundles the order contains **component** lines (and a group reference), not the bundle parent line (section 5.4). The handler has no bundle awareness, and `properties` presence on component lines is unverified.

---

## 3. Constraints and limitations found

1. **Cart permalinks are legacy.** Shopify: "Cart permalinks are a legacy feature", they "won't add new features to them", and the successor (Cart and Checkout Permalinks) "doesn't yet support cart notes, cart attributes, or line item properties". (https://shopify.dev/docs/apps/build/checkout/create-cart-permalinks). The current link format still works but is on a frozen, legacy path; the successor cannot carry our attribution at all.
2. **Legacy permalink properties:** up to 25 line item properties, only on the *first* product, base64 URL-encoded JSON in `properties` (same page). Confirms the ADR 0002 consequence.
3. **Permalink goes to checkout by default**; `storefront=true` sends buyers to the online-store cart instead (same page). That would be a minimal alternative (cart, not PDP), but still no PDP and no bundle chooser.
4. **Cart attributes/properties are not available in the new permalink format**, so we cannot "upgrade" to the successor and keep attribution.
5. **Bundles from Shopify's free Bundles app are fixed bundles and multipacks only**; mix-and-match needs a third-party app or custom Cart Transform (https://help.shopify.com/en/manual/products/bundles/eligibility-and-considerations).
6. **Bundles are incompatible with subscriptions/selling plans, `checkout.liquid`, and cannot be added when editing an order** (same page; https://help.shopify.com/en/manual/products/bundles/shopify-bundles).
7. **Web pixels cannot write to the cart/DOM** (section 5.6), so they cannot be the capture mechanism.
8. **`landing_site` and customer-journey data are weakened signals** (section 5.3).
9. **Functions plan limits:** custom apps containing Functions need Plus; public apps work on any plan (section 5.5).

---

## 4. Findings by research topic

### 4.1 Cart permalinks

- Legacy format `https://{shop}.myshopify.com/cart/{variant_id}:{quantity}(,...)`; `properties` (base64url JSON, first product only, max 25), `note`, `attributes[key]=value` (multiple allowed), `ref`, `discount={code}` (comma-separated, codes containing a comma not allowed), `checkout[...]` prefill, `storefront=true`, `payment=shop_pay`, `access_token` / `source_name` for sales-channel attribution. Selling plans do not work. Cannot bypass storefront password.
  Source: https://shopify.dev/docs/apps/build/checkout/create-cart-permalinks
- Status: legacy, no new features; new "Cart and Checkout Permalinks" are the default recommendation but do not support notes, cart attributes or line item properties (same page).
- Implication: the cart permalink can ALSO carry `attributes[...]` (cart-level) and `discount`. So a *cart-first* variant of the old link (`/cart/{variant}:1?storefront=true&attributes[...]=...`) is technically possible, but it bypasses the PDP (the customer's requirement) and rides a legacy feature.

### 4.2 Passing attribution from a PDP link to the cart

- **Ajax Cart API** (https://shopify.dev/docs/api/ajax/reference/cart):
  - `/cart/add.js` accepts `items[]` with `id`, `quantity`, `properties` (object). Same variant with different properties splits into separate lines.
  - `/cart/update.js` accepts `attributes` (object), `note`, `discount`, `updates`. If a `variant_id` does not match an existing line it adds one.
  - `/cart/change.js` `properties` **replaces the entire object**; to clear, the line must be removed.
  - Underscore-prefixed line item properties (`_foo`) are hidden at checkout but visible on the admin order page; they remain in Liquid `line_item.properties` and the Ajax API, so themes must hide them manually.
  - Cart attributes with a **double-underscore** prefix (`__`) are not exposed in Liquid `cart.attributes` or the Ajax API (private).
  - Line item keys are not persistent when properties/discounts change.
- **Liquid `line_item.properties`**: customers/themes capture via `properties[name]` form inputs or the Ajax API; `_` prefix hides at checkout (https://shopify.dev/docs/api/liquid/objects/line_item).
- **Capture pattern (theme JS):** read `vip_campaign` from `location.search` on landing -> persist (localStorage and/or cookie) -> write to the cart via `/cart/update.js` attributes and/or `properties` on add. The Online Store theme architecture is the only place this can run: theme app extensions (app embed/app blocks) can ship JavaScript assets to Online Store 2.0 themes without editing theme code (https://shopify.dev/docs/apps/build/online-store/theme-app-extensions). Plan/custom-app applicability of theme app extensions is not stated on that page -> **unverified**.
- **Persistence/tradeoffs:**
  - The customer may open the link, browse, and add later -> we must persist beyond the landing page view. Browser storage works per browser only.
  - Cross-device (open email on phone, buy on desktop) loses attribution unless the link is opened on the buying device. Inherent; no Shopify mechanism documented to carry it.
  - Shopify's own landing/referrer cookies were removed (section 5.3), so we should not depend on them.
  - Cart token cookie lifetime / whether attributes on an empty cart persist: **unverified** (not in the fetched Ajax docs). Must be tested in the real store.
  - Whether `__`-prefixed cart attributes can be *written* from `/cart/update.js` (they cannot be read back): **unverified**. Test before choosing the key name; a visible key such as `campaign_key` is the verifiable fallback.
  - Order-level mapping of cart attributes: GraphQL `Order.customAttributes` is "additional information that has been attached to the order" (https://shopify.dev/docs/api/admin-graphql/latest/objects/Order); the REST/webhook shape is `note_attributes: [{name, value}]` (shown in sample JSON at https://shopify.dev/docs/api/admin-rest/latest/resources/order). That cart attributes become these fields is the established behaviour but is not spelled out in a single primary-source sentence I could fetch -> treat as **unverified** until confirmed with a test order. (A community thread reported intermittent non-carryover for Storefront-API-set attributes; lead only: https://community.shopify.dev/t/cart-attributes-rarely-carry-over-to-customattributes-on-order-object/23367 .)

### 4.3 Orders webhook payload and journey data

- Sample `orders/updated` payload shows `note_attributes` (array of `{name,value}`), `landing_site`, `referring_site`, `source_name`, `discount_codes`, `line_items[].properties`, top-level `line_item_groups`, and `sales_line_item_group_id` on lines (https://shopify.dev/docs/api/webhooks/latest). In samples these are empty/null, so field existence is confirmed, content behaviour is not.
- REST Admin API is legacy since 2024-10-01 and new public apps must use GraphQL from 2025-04-01 (https://shopify.dev/docs/api/admin-rest/latest/resources/order). Webhook payloads remain JSON; the REST `landing_site` / `referring_site` have no description or deprecation note on that page.
- **GraphQL `Order`:** `landingPageUrl`, `landingPageDisplayText`, `referrerUrl`, `referrerDisplayText`, `referralCode`, `customerJourney` are **deprecated**; `customAttributes`, `sourceName`, `discountCodes`, `customerJourneySummary` are current. Needs `read_orders` (60-day window unless `read_all_orders`) (https://shopify.dev/docs/api/admin-graphql/latest/objects/Order).
- **`CustomerJourneySummary`** (`firstVisit`, `lastVisit`, `moments`, `ready`, `daysToConversion`): `ready` is false while attribution is still being computed; `momentsCount` null in that case (https://shopify.dev/docs/api/admin-graphql/latest/objects/CustomerJourneySummary). **`CustomerVisit`** has `landingPage`, `referrerUrl`, `utmParameters` (campaign/content/medium/source/term), `source`; only `source` and `occurredAt` are guaranteed non-null (https://shopify.dev/docs/api/admin-graphql/latest/objects/CustomerVisit).
- Shopify itself points to `customerJourneySummary.lastVisit.landingPage/referrerUrl` as the replacement after it stopped setting the `_landing_page`, `_orig_referrer`, `_tracking_consent` cookies on 2025-09-15 (https://shopify.dev/changelog/trackingconsent-landingpage-origreferrer-cookies-will-no-longer-be-set) and `_shopify_y`/`_shopify_s` from 2026-01-01 (https://shopify.dev/changelog/posts/shopifyy-and-shopifys-cookies-will-no-longer-be-set).
- Whether `customerJourneySummary` is included in webhook payloads: not in the REST sample payload; a community thread says it is not (lead only: https://community.shopify.dev/t/do-shopify-provides-utm-param-in-webhooks-or-how-much-time-is-taken-for-utm-params-to-show-on-customerjourney-field-of-orders/11876) -> **unverified**; assume a follow-up GraphQL call (needs the Admin API token/scope and the `ready` flag) would be required.
- Whether REST/webhook `landing_site` is still reliably populated and which visit it reflects: **unverified at a primary source**. Community leads say it can reflect an older session for returning visitors. Do not rely on it for authorization.
- `source_name` examples: web, mobile_app, pos (GraphQL Order doc). Not a campaign identifier.

### 4.4 Bundles and how they appear in cart/order

- Shopify's bundle model: fixed bundles and multipacks (the free first-party Shopify Bundles app, all plans), customised bundles (mix-and-match) via Cart Transform / third-party apps (https://shopify.dev/docs/apps/build/product-merchandising/bundles, https://help.shopify.com/en/manual/products/bundles/shopify-bundles, https://help.shopify.com/en/manual/products/bundles/eligibility-and-considerations).
- **Cart:** Online-store cart shows the bundle parent; components are exposed via `item_components` (Liquid `line_item`, cart-only). Discounts for components are applied to the parent line (https://shopify.dev/docs/api/liquid/objects/line_item).
- **Checkout:** a group of lines. **Orders:** order lines are the **components**, each referencing the bundle parent; orders list component SKUs, not the bundle SKU (https://shopify.dev/docs/apps/build/product-merchandising/bundles, https://help.shopify.com/en/manual/products/bundles/shopify-bundles).
- **Admin GraphQL:** `LineItem.lineItemGroup` -> `LineItemGroup { id, title, quantity, productId, variantId, variantSku, customAttributes }`; product/variant/SKU are optional (https://shopify.dev/docs/api/admin-graphql/latest/objects/LineItemGroup). Note `customAttributes` exists on the group (bundle-level attributes), which hints that Shopify has a place for per-bundle attributes.
- **Webhooks:** since Admin API **2025-01** the orders webhook includes `sales_line_item_group_id` on lines to indicate bundle membership (https://shopify.dev/changelog/posts/update-in-orders-webhook-to-view-bundles-and-their-components). The changelog does not say whether line item properties/attributes are included for components. Top-level `line_item_groups` appears in the webhook reference but samples are empty. Parent resolution via `line_item_groups[].id` / `parent_line_item_id` is from a community answer only (lead: https://community.shopify.dev/t/nested-cart-lines-how-to-receive-parentrelationship-via-webhooks/26738) -> **unverified**; for bundle parent product/variant details use GraphQL `LineItem.lineItemGroup`.
- **Do properties/cart attributes survive for bundles?** Cart attributes are order-level and independent of line structure, so they survive by construction (subject to section 4.2 caveats). Line-item properties on the bundle parent line -> component lines: **unverified / not documented**. Treat as not guaranteed.
- **Impact on our handler:** it matches `line_items[].product_id` against `CampaignProduct.shopify_product_id`. If the registered VIP product is a *component* of the bundle, its component line still carries its own `product_id` (matches today), but `_campaign_key` may be absent. If the registered VIP product is the *bundle parent*, the order has no line with that `product_id` (only components + a group reference) -> `no_matching_product` ("ignored") today, i.e. a silent miss. This is the single most important code-level finding. Also: `CampaignDelivery` is keyed by `shopify_line_item_id`, so one bundle purchase = several component lines = potentially several deliveries/emails unless grouped (open question).
- Bundles exclude selling plans; require upgraded checkout (https://help.shopify.com/en/manual/products/bundles/eligibility-and-considerations).

### 4.5 Discounts for bundle offers, Functions, Cart Transform, plans

- Discount codes and automatic discounts work on bundles; the discount is computed on the parent then allocated to components by price weight; product/collection discounts must include the parent bundle (https://help.shopify.com/en/manual/products/bundles/shopify-bundles). Bundle discount routes: discount code, manually set bundle price, or Cart Transform.
- **Discount Function API:** one function = one discount (code or automatic), classes ORDER/PRODUCT/SHIPPING. Input can read `cart.attribute(key:)` and `lines.attribute(key:)` (line attributes match Liquid `line_item` properties). Up to 25 active discount functions per store. If a run fails the discount is skipped and checkout continues (https://shopify.dev/docs/api/functions/latest/discount). So **yes, a discount function can apply campaign-specific pricing based on a cart attribute or line property**.
- **Cart Transform Function:** `lineExpand`, `linesMerge`, `lineUpdate`; input can read `cart.attribute(key:)` and `cart.lines.attribute(key:)`; `lineUpdate` only for dev stores and Shopify Plus; `blockOnFailure` optional; not supported in Create Order API, order edit, subscriptions/pre-order (https://shopify.dev/docs/api/functions/latest/cart-transform). `linesMerge` accepts `attributes` (what they do downstream is not explained on the page -> **unverified**).
- **Plans:** public (App Store) apps containing Functions work on any plan; "Only stores on a Shopify Plus plan can use custom apps that contain Shopify Function APIs"; some capabilities Plus-only (https://shopify.dev/docs/apps/build/functions). Practical reading: if the bundle offer needs custom logic (campaign-only price), a non-Plus store needs a public/App-Store bundle or discount app; a custom Function needs Plus.
- Discount "combinations": functions run concurrently and combine according to the combination rules on the discount node (Discount Function page). Shareable discount links apply one discount per link and combine per the store's combination rules (https://help.shopify.com/en/manual/discounts/managing-discounts).

### 4.6 Theme side and other capture channels

- **Online Store 2.0 + theme app extension / app embed:** the supported way to ship capture JavaScript without editing the theme (https://shopify.dev/docs/apps/build/online-store/theme-app-extensions). Requires an app (public or custom) - the storefront code lives in a theme/extension repo separate from this Laravel API (same split as ADR 0008, where the theme side was out of scope for this repo).
- **Alternative with no app:** a snippet added to `theme.liquid` / a theme section. Lowest effort; theme-update risk and ownership in the theme repo.
- **Web pixels / customer events:** run in a sandbox; DOM/cart writing is not supported; they snapshot cart data at render for reading only. Useful to *report* `page_viewed` URLs, not to set cart attributes (https://shopify.dev/docs/api/web-pixels-api, https://shopify.dev/docs/apps/build/marketing/pixels). Shopify recommends Web Pixels (or browser APIs) over the removed cookies for persisting landing page/referrer (changelog in 4.3). Consent: pixels depend on customer privacy consent (Customer Privacy API) - the landing-param capture for our own functional attribution is not analytics, but whether consent rules treat it as functional is a legal question for Scott (**unverified**).
- **Checkout UI extensions / checkout attributes:** a Checkout UI extension could write checkout-level attributes late, but the capture of the original param still has to happen on the storefront. Not researched in depth; adds a third deployable. **Unverified** for our needs, not recommended unless the theme path fails.

### 4.7 Alternatives compared

| | A. Cart attribute via PDP snippet | B. Line-item property on add-to-cart | C. landing_site / UTM / customerJourneySummary | D. Campaign discount code (auto via link) | E. Pre-created cart (Storefront `cartCreate`) then redirect | F. Cart Transform / Function |
|---|---|---|---|---|---|---|
| Attribution reliability | Good if capture runs on landing and persists; lost on cross-device or storage clearing; last-campaign-wins if two campaigns in one cart (mitigate with a per-product map) | Exact per line when the add goes through our form; **not guaranteed for bundle lines** (unverified propagation to components) | Weak: `landing_site` unverified, deprecated GraphQL landing fields, journey data async (`ready`) and may not be in webhook; reflects session, not the purchased item | Reliable *if the customer keeps the code*; one code per campaign (or per campaign+product); can be removed at checkout (help.shopify) or never applied if the link is opened on another device | Reliable for what we pre-load, but cart creation is per recipient or generic; customer can still edit; bundle add after the fact is still a cart edit | Reads attributes/properties; adds no new capture channel by itself |
| Bundle compatibility | High (order-level, line-structure independent) | Low-medium (depends on bundle add path) | Neutral | High (bundle discounts apply to parent via codes; code visible in `discount_codes`) | Medium (we would pre-add one product; bundle chosen later) | High but custom-built bundles |
| Effort | Low-medium: theme JS + handler change | Low (already exists) + theme JS | Low to read, medium to do properly (GraphQL, polling `ready`) | Medium: Shopify admin discount per campaign, ops overhead, link format | High: Storefront API token, cart lifecycle, redirect service, cart expiry | High; needs Plus for custom app, or a public app |
| Risk | Theme change; JS blocked/ad-block; consent; empty-cart persistence (unverified) | Hidden property may be stripped by themes/bundle app | Silent mis-attribution; API/version drift | Discount abuse, forwarded codes, stacking rules, admin overhead | Orphan carts, expiry unknown, more moving parts | Platform/plan lock-in; failures silently skip |
| Fits ADR 0002 fail-safe | Yes if used only when unambiguous, else fail | Yes (current contract) | No as an auto-resolver (it would be guessing); OK as admin hint | Yes as an explicit key (but changes the contract from "key" to "code") | Yes (attributes explicit) | Yes (reads explicit data) |
| Needs app / Plus | Theme code (or small theme app extension); no Plus | No | Admin API access (`read_orders`) for GraphQL | No | Storefront API token (custom app) | Public app any plan; custom app Plus |

Verdict: **A + B together (A as the bundle-safe carrier, B kept as the exact per-line carrier for single products)**, with D and C as optional supporting signals, E/F only if a specific business need appears.

### 4.8 Webhook topics and HMAC

- HMAC header `X-Shopify-Hmac-Sha256`; duplicates identified by `X-Shopify-Webhook-Id`; ordering not guaranteed across topics for the same resource (use `X-Shopify-Triggered-At` / `updated_at`); do not rely on webhooks alone, run reconciliation by `updated_at` (https://shopify.dev/docs/apps/build/webhooks). This matches the existing design (inbox dedup; `orders/updated` throws until `orders/paid` has been processed).
- Subscriptions are created in `shopify.app.toml` or via the GraphQL Admin API (same page). **No new topic is required** for this change: `orders/paid`, `orders/updated`, `orders/cancelled` carry `note_attributes`, `line_items[].properties`, `sales_line_item_group_id`, `line_item_groups`.
- `orders/create` vs `orders/paid`: the sample payload for both shows the same shape (empty `note_attributes` in samples). Topic description wording was not retrievable in this session -> **unverified**; stay on `orders/paid` as today (payment confirmed).
- The payload version follows the **webhook subscription's** API version, not `config/shopify.php` `api_version` (`2025-10`, used for outbound calls). The Shopify subscription's version must be >= `2025-01` for `sales_line_item_group_id`. The version currently configured on the existing subscriptions is **unknown to this research** -> confirm in Shopify admin.

---

## 5. Recommended architecture

```
Klaviyo email  (one CTA per campaign product)
  |  https://{store}/products/{handle}?variant={variantId}&vip_campaign={campaign_key}&utm_source=klaviyo&utm_medium=email&utm_campaign={campaign_key}
  v
Shopify PDP (Online Store 2.0)  -- bundle offer block and normal Add to cart both on the page
  |  Storefront script (app embed / theme snippet):
  |   1. read vip_campaign from the URL; validate against ^[a-z0-9-]{1,64}$
  |   2. persist {key, product_handle/product_id, ts} in localStorage + first-party cookie (TTL = business decision)
  |   3. POST /cart/update.js  attributes: { <attr key>: <key> }   (re-assert on cart/page load if missing)
  |   4. on the plain single-product add: add properties[_campaign_key]=<key> via the product form / /cart/add.js
  v
Cart -> Checkout (bundle expands into component lines; attributes carry to the order)
  v
Shopify webhooks (orders/paid, orders/updated, orders/cancelled)  [HMAC, inbox dedup - unchanged]
  v
CampaignOrderPaidHandler
  1. Expand bundle awareness: group lines by sales_line_item_group_id; treat bundle parent product id (line_item_groups / GraphQL fallback) as a candidate match
  2. Resolve campaign, strictly in this order:
       a. line property _campaign_key on that line (or on the group's parent line)  -> source = line_property
       b. order note_attributes entry (single key)                                  -> source = cart_attribute
          accepted ONLY if the key maps to an active campaign that has a CampaignProduct for this line's product
          and no other distinct campaign key is present for it
       c. otherwise: Attribution Failure (existing fail-safe)
  3. existing checks unchanged: active campaign, CampaignProduct exists, response exists, vip tag, no reading overlap
  v
CampaignDelivery (pending) -> dispatcher -> email -> Shopify fulfilment   (unchanged)
Failure -> failed + NotifyCampaignFailureJob -> admin repair (ADR 0005), with the order's landing_site / UTM / discount code shown as a *hint only*
```

**Mapping onto the ADRs:**
- ADR 0002 stays true in spirit: attribution still comes from an explicit, hidden, campaign-authored key; the system still never guesses a campaign when the key is missing/ambiguous; failures still fail safe. What changes is *where* the key may be read from (line property first, then an unambiguous cart attribute). The ADR's rejection of cart attributes was driven by the two-campaign-products-in-one-cart ambiguity; rule 2b above resolves exactly that by requiring unambiguity, and failing safe otherwise. This should be recorded as a new ADR that supersedes/amends 0002 (not edited in place).
- ADR 0005: unchanged. Admin re-pair remains the recovery; add the extra hints (landing_site, UTM, discount codes, source of the key) to the failure view so the admin can diagnose the PDP path.
- ADR 0001: unchanged (same isolated routes/tables).

**Design choices to settle:**
- Cart attribute name: visible (e.g. `campaign_key`, verifiable in Liquid/Ajax) vs private `__campaign_key` (hidden, write path unverified). Test both on the real store first.
- Two campaigns in one cart: store a per-product map (`{"<product_id>":"<key>"}` serialised) rather than a single key; resolution 2b then uses the map for that product. Costs a little JS; removes the last-click-wins problem.
- Cookie/storage TTL (e.g. 7 or 30 days) and whether a later click on another campaign overrides.
- Optional: if Scott wants the offer price tied to the campaign, add a discount (code or automatic/Function reading the same attribute). This is independent of attribution but shares the key.

**Fallbacks:**
- JS blocked / key not written -> fail-safe + admin repair (same as today).
- Optional second signal for diagnosis only: `discount_codes` (if campaign discount used), `landing_site`, and on demand a GraphQL `customerJourneySummary.lastVisit.utmParameters` lookup from the admin delivery screen.
- Keep the old cart-permalink generator behind a switch for rollback, and as the "buy this single item now" fast path if Scott wants both links.

---

## 6. Impact on existing code (description only, not changed)

| File / class | Change |
|---|---|
| `app/Services/CampaignEmail/CampaignLinkGenerator.php` | Add a PDP-link method (product handle + variant + `vip_campaign` + UTM); keep `generate()` for the legacy link/rollback. Needs the product handle (see next row). |
| `app/Models/UnlistedProduct` / `CampaignProduct` + product sync (`UnlistedProductSyncService`) | The PDP URL needs the product `handle`; confirm whether it is already snapshotted, otherwise add it to the Shopify-owned fields synced. |
| `app/Http/Controllers/Admin/MarketingCampaignController.php` (line ~55) and views under `resources/views/admin/marketing_campaigns/` | Show/copy the PDP link per product (and optionally the legacy link). |
| `app/Services/CampaignEmail/Webhooks/CampaignOrderPaidHandler.php` | `resolvePairing()` (lines 213-244) must also read `note_attributes` and the key's unambiguity; add bundle awareness (group lines via `sales_line_item_group_id` / `line_item_groups`; match bundle parent product id); decide delivery-per-component vs per-group. |
| `app/Services/CampaignEmail/Webhooks/CampaignOrderCancelledHandler.php` and `CampaignOrderUpdatedHandler.php` | Cancelled: refunded line item ids must map correctly when deliveries are keyed per component or group. Updated: product-id check (`line_items.product_id`) must also see bundle parent products. |
| `app/Models/CampaignDelivery` + migration | Optional `attribution_source` (line_property / cart_attribute) and possibly `shopify_line_item_group_id` for diagnostics and grouping. |
| Admin delivery failure screen (`CampaignDeliveryAdminService`, views) | Show attribution hints (source of key, landing_site, discount codes) for ADR 0005 repair. |
| `config/campaign_email.php` / `config/shopify.php` | Attribute key name, URL param name, accepted-key regex; webhook payload version note. |
| Tests | `tests/Unit/Services/CampaignEmail/CampaignLinkGeneratorTest.php` (new link), campaign webhook feature tests (line-property path, cart-attribute path, ambiguity, bundle component, bundle parent, group dedup), as per repo rule "every change tested". |
| Docs | New ADR (amends 0002), update `CONTEXT.md` "Campaign Key" and "Attribution Failure", `Campaign-Email-Manual-Testing-Guide.md`. |
| **Outside this repo** | Storefront capture script (theme/theme app extension) and any bundle/discount configuration in Shopify admin - separate deliverable, like ADR 0008. |
| Unchanged | Routes, HMAC middleware, `WebhookInbox`, delivery lifecycle, mailer, fulfilment, `ShippingScheduleResolver`. |

---

## 7. Risks

1. **Silent miss for bundle parents** (no line with the registered `product_id`) - handler currently returns `ignored`. Must be detected explicitly.
2. **Bundle component property propagation unknown**: do not make the line property the only carrier.
3. **Cross-device / cleared-storage loss**: customers who open on mobile and buy on desktop fail safe; expect more manual repairs than before (previously the link carried the key into the cart directly).
4. **Mis-attribution in multi-campaign carts** if a single-value cart attribute is used; mitigated with the per-product map and the unambiguity rule.
5. **Theme drift**: theme updates can remove the snippet; add a monitoring check (failure rate of `missing key`).
6. **Plan lock-in** if custom Functions are chosen (Plus).
7. **Hidden prerequisites unverified:** empty-cart attribute persistence, private-attribute write path, webhook payload version, `landing_site` reliability.
8. **Privacy/consent** for storing the campaign param in a cookie/localStorage (unverified legal position).
9. **Unlisted product behaviour on PDP** (that VIP "unlisted" products are reachable by direct PDP URL and can show the bundle block): not verified here; confirm with a test.

---

## 8. Test plan for the unverified points (do in a dev store, before building)

1. Open `/products/{handle}?vip_campaign=x`; run `fetch('/cart/update.js', {attributes})` on an empty cart; reload; check `/cart.js`; complete a test order; inspect the `orders/paid` payload for `note_attributes`.
2. Repeat with a `__`-prefixed attribute name.
3. Create a fixed bundle (Shopify Bundles app) and a multipack; add via PDP with `properties[_campaign_key]`; inspect payload: do component lines carry properties? is `line_item_groups` populated? what is `sales_line_item_group_id` vs `product_id`?
4. Confirm the webhook subscription API version (>= 2025-01).
5. Capture `landing_site`, `referring_site` and, via GraphQL, `customerJourneySummary.lastVisit` for the same test order, to judge the fallback value.

---

## 9. Open questions to confirm with Scott

1. **Which bundle mechanism?** Shopify Bundles app (fixed/multipack), a third-party mix-and-match app, or a custom Cart Transform? Determines how bundle lines look in the order and whether Functions are even needed.
2. **Shopify plan (Plus or not)** and whether a public app is acceptable for any custom discount/bundle logic.
3. **Is the VIP product the bundle parent or a component?** And should one bundle purchase produce one campaign email or one per component?
4. **Should the campaign link auto-apply a discount / bundle price** (then a code or discount Function reading the same attribute), or is the bundle offer generally available?
5. Acceptable attribution loss rate for cross-device/late purchases, and desired TTL for the stored campaign (7/30 days)?
6. Who owns the storefront code (theme vs a theme app extension), and is it acceptable to add a capture script + cookie/localStorage (consent policy)?
7. Should the legacy "straight to checkout" link remain available for single-product campaigns?

---

## 10. Sources (primary only)

- Cart permalinks (legacy status, format, properties/attributes/note/discount): https://shopify.dev/docs/apps/build/checkout/create-cart-permalinks
- Ajax Cart API: https://shopify.dev/docs/api/ajax/reference/cart
- Liquid `line_item` (properties, item_components): https://shopify.dev/docs/api/liquid/objects/line_item
- Order REST (legacy status, sample payload): https://shopify.dev/docs/api/admin-rest/latest/resources/order
- Order GraphQL: https://shopify.dev/docs/api/admin-graphql/latest/objects/Order
- CustomerJourneySummary: https://shopify.dev/docs/api/admin-graphql/latest/objects/CustomerJourneySummary
- CustomerVisit: https://shopify.dev/docs/api/admin-graphql/latest/objects/CustomerVisit
- LineItemGroup: https://shopify.dev/docs/api/admin-graphql/latest/objects/LineItemGroup
- Webhook reference (sample payloads): https://shopify.dev/docs/api/webhooks/latest
- Webhook best practices (HMAC, duplicates, ordering, reconciliation): https://shopify.dev/docs/apps/build/webhooks
- Changelog, bundle fields in orders webhook (2025-01): https://shopify.dev/changelog/posts/update-in-orders-webhook-to-view-bundles-and-their-components
- Changelog, `_landing_page` / `_orig_referrer` / `_tracking_consent` cookies removed: https://shopify.dev/changelog/trackingconsent-landingpage-origreferrer-cookies-will-no-longer-be-set
- Changelog, `_shopify_y` / `_shopify_s` cookies removed: https://shopify.dev/changelog/posts/shopifyy-and-shopifys-cookies-will-no-longer-be-set
- About product bundles (developer): https://shopify.dev/docs/apps/build/product-merchandising/bundles
- Shopify Bundles app (Help Center): https://help.shopify.com/en/manual/products/bundles/shopify-bundles
- Bundles eligibility and considerations: https://help.shopify.com/en/manual/products/bundles/eligibility-and-considerations
- Shopify Functions overview (plan availability): https://shopify.dev/docs/apps/build/functions
- Discount Function API: https://shopify.dev/docs/api/functions/latest/discount
- Cart Transform Function API: https://shopify.dev/docs/api/functions/latest/cart-transform
- Theme app extensions: https://shopify.dev/docs/apps/build/online-store/theme-app-extensions
- Web Pixels API / pixels: https://shopify.dev/docs/api/web-pixels-api , https://shopify.dev/docs/apps/build/marketing/pixels
- Storefront API `cartCreate`: https://shopify.dev/docs/api/storefront/latest/mutations/cartCreate ; `cartAttributesUpdate`: https://shopify.dev/docs/api/storefront/latest/mutations/cartattributesupdate
- Discount links (Help Center): https://help.shopify.com/en/manual/discounts/managing-discounts

**Leads only (community, not evidence):** https://community.shopify.dev/t/do-shopify-provides-utm-param-in-webhooks-or-how-much-time-is-taken-for-utm-params-to-show-on-customerjourney-field-of-orders/11876 , https://community.shopify.dev/t/nested-cart-lines-how-to-receive-parentrelationship-via-webhooks/26738 , https://community.shopify.dev/t/cart-attributes-rarely-carry-over-to-customattributes-on-order-object/23367 , https://community.shopify.dev/t/how-to-reliably-attribute-orders-to-custom-links-short-urls-campaigns/20706

**Not verified at a primary source (summary):** `?variant=` PDP param behaviour; cart attribute -> `note_attributes` mapping sentence; empty-cart attribute persistence and cart cookie lifetime; writing `__` cart attributes; properties propagating to bundle component lines; `customerJourneySummary` presence in webhooks; REST/webhook `landing_site` reliability; webhook subscription API version in use; theme app extension plan/custom-app applicability; `orders/create` vs `orders/paid` topic wording; consent treatment of the capture cookie.
