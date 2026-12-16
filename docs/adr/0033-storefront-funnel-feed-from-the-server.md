# 0033 — Storefront Funnel Feed from the Server

**Status:** accepted. The spike (`.scratch/storefront-funnel-delivery/issues/01`) was skipped; the proxy's latency and behaviour are checked on the dev store once the endpoint exists.

## Context
The storefront widget reads every active funnel from one app metafield (`zymox_funnels.config`) that the theme embed copies into the HTML of every page. Shopify caps a JSON metafield at 131,072 bytes, so the 25th funnel (about 5.5 KB each) fails to sync. Even without the cap, 100+ funnels would add about 550 KB to every page of the store, and the stock lookup (`all_products[handle]`) silently stops working past 20 products on a page. The merchant needs 100+ funnels, and the product is not live yet, so nothing has to be migrated.

## Decision
Funnels reach the storefront from our own database through the Shopify app proxy, and each page receives only the funnels that apply to it.

- On every successful sync the backend publishes the funnel to a **feed**: one row per published funnel (its storefront payload) plus an indexed table of its trigger products, collections and tags. A funnel is hidden first and shown last: unpublished before its rules are removed, published after its rules are written, unpublished when a sync fails.
- The widget sends the **page context** (product, collections, tags, cart) to a signed app proxy endpoint and renders what comes back. The backend matches with indexed queries and returns a superset; the widget keeps its existing matching and schedule checks as the final filter.
- Live stock of the returned funnels' variants is read from Shopify by the backend with a 60-second cache.
- A tiny app metafield carries a **feed version** and the published count. The theme embed prints it, the widget keys its per-session cache on it and skips the request when the count is zero.
- The old inline config, the stock loop and the `zymox_funnels.config` metafield are removed in the same release. There is one system, not two.

## Alternatives rejected
- **Shard the config into several metafields:** every page would still carry every funnel; a hard 128 KB per piece and about 550 KB of page weight at 100 funnels.
- **Per-funnel metafields with an inverted index in Liquid (products, collections, tags):** no runtime dependency on our server, but it needs a write per trigger product, collection and tag on every change, repair when collections or products change, and relies on two Liquid behaviours Shopify does not document (computed-key reads of app metafields, app-owned reads). The silent drift between index and funnels is the main risk.
- **Metaobjects:** Liquid reads at most 20 entries by handle per page (50 per loop, 250 paginated), and Liquid access to app-owned types is not documented.
- **Storefront API from the browser:** an extra token and scope, and Shopify's docs conflict on whether a public token reads these.
- **Draft-order discounts (the UFE app's method):** unrelated to this problem and rejected earlier (ADR 0032).

## Consequences
- The number of active funnels is limited only by our database. The remaining Shopify-imposed ceilings are in the discount path: about 30 funnels sharing one exact variant (10 KB per variant), 100 variants and 20 products per funnel (validation config).
- Offers depend on our server being reachable. The checkout discount runs inside Shopify and does not. If the feed fails the widget shows nothing (fail closed).
- Every funnel in the feed has completed its sync, so an offer is never shown for a discount that may not apply. A funnel being edited keeps its previous published version until the new sync succeeds; a failed sync hides it.
- Stock can be up to 60 seconds old; Shopify still refuses an unavailable item at checkout.
- All matching funnels are shown, as today. There is no display cap; the backend logs when more than 25 match one page.
- The app proxy's latency and caching are not documented; the spike measures them before the build is committed.
