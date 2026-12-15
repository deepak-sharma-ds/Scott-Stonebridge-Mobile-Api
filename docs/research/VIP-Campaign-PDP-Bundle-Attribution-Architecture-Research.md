# VIP Campaign: PDP Landing, Bundles and Order Attribution - Architecture Research

Research date: 2026-12-02; **Revision 5 (final audit) 2026-12-04**. See the changelog below; revisions 4, 3 and 2 are kept beneath it. Type: read-only architecture research. No application code, migrations or tests were changed.

**Superseded by the grilling session (2026-12-04).** The product decisions made afterwards live in [the spec](../../.scratch/vip-campaign-pdp-attribution/spec.md) and ADRs [0032](../adr/0032-campaign-delivery-per-unit-and-repeat-purchase-hold.md), [0033](../adr/0033-unresolvable-vip-lines-always-needs-review.md) and [0034](../adr/0034-campaign-authorization-fixed-at-order-time.md), and they win over this report. In particular, this report's product-default response bodies, weaker-evidence attribution tiers, cart-level evidence/ledger and promotional-footer split are **not adopted**: unresolvable Vip lines always go to Needs Review, evidence is the `_campaign_key` line property only, deliveries are per unit with Repeat Purchase held, and the footer stays as it is.

**Precedence rule (rev 5).** The sections headed **V5-1 to V5-5** (after the changelogs, before section 1) are the authoritative business contract. Where any text in sections 1-10 disagrees with a V5 rule, the V5 rule wins; the stale text has either been corrected in place or carries a `[v5: ...]` pointer. This document is research and business-rule finalisation only: it contains no implementation plan, task breakdown or effort commitment (the roadmap in section 9 is historical sizing from earlier revisions and is not re-baselined).

Relationship to earlier work: `docs/VIP-Campaign-Product-Page-Bundle-Attribution-Research.md` (2026-11-17) already covers cart attributes vs line properties and the bundle webhook shape. This document does not repeat it. It adds: a deeper code review, the Klaviyo side (absent before), the real meaning of "delivery" in this codebase, a click-ledger attribution design, explicit bundle/partial-linkage rules, a rebuild-vs-reuse verdict, and a roadmap. Where the two disagree, this document is newer and says so.

Evidence labels used throughout:

- **[V]** verified at a primary source (URL given).
- **[V-help]** verified at a vendor help-centre page (still first party).
- **[LEAD]** community thread or third-party page. Not evidence.
- **[U]** UNVERIFIED. Could not confirm at a primary source; must be tested before it is relied on.
- **[I]** my inference or design judgement, not a fact about a platform.

Note on method: web pages were read through a summarising fetch tool, so quotes are short paraphrases rather than raw page text. Anything load-bearing should be re-checked in the dev store (section 10 lists the tests).

## Changelog / revision 5 - final audit (2026-12-04)

Revision 5 follows three independent audits (red-team scenario matrix, primary-source re-verification, code-reality check against branch `ds-shopify-bundle-app-backend` at HEAD `f3dbb15`). Documentation only; no application code changed. The claims relied on below were re-checked by the editor against the code and ADR 0031 (`docs/adr/0031-offer-product-with-variant-dropdown-chosen-per-funnel.md`) on 2026-12-04; where a claim could not be re-checked it carries its audit label.

**What is new**

1. **V5-1 Final business rules (v5):** one consolidated, numbered contract (BR-01 onward) covering links and click evidence, attribution, order eligibility with a live order-state check, product classification, delivery-unit identity, template chain and held queue, send timing and volume, refunds, campaign/funnel lifecycle, recipients, cutover, reporting, permissions and retention.
2. **V5-2 Decision register:** every rule marked DECIDED (by the owner so far), RECOMMENDED-DEFAULT (needs client confirmation) or BLOCKING-OPEN; includes the service-versus-marketing email classification analysis (research, not legal advice).
3. **V5-3 Fix-contradictions pass:** all 16 contradictions found by the audit resolved or pointed at a v5 rule; stale code references and the section 2.8 funnel limits rewritten for ADR 0031; three new platform limits folded into the evidence design.
4. **V5-4 Scenario coverage matrix (final)** and the remaining [U] list, split into experiments that can change the design and confirmations.
5. **V5-5 Readiness verdict.**

**Facts that change earlier text**

- **ADR 0031 (2026-12-03, after revision 4) changed the funnel limits.** A funnel now needs at least 2 distinct products (variants of one product count once; one product with quantity 2 is no longer a valid funnel), at most 20 distinct products and 100 variants (`config/bundles.php:72-73`, `FunnelService.php:179-186`), and its Discount Function config must be at most 10,000 bytes (`config/bundles.php:76`, `FunnelService.php:326`, `FunnelSyncService.php:208-227`). Default `variant_selection` is `separate`. Revision 4's "1 to 20 items, total quantity at least 2, same product twice via two variants" no longer holds; section 2.8 is rewritten.
- **Unlinking a product does not make the send job fail its deliveries (rev 2 changelog bullet and 2.7 #15 were wrong).** `campaign_deliveries.campaign_product_id` becomes NULL, and `dispatchDue()` and `overdueCount()` both filter `whereNotNull('campaign_product_id')` (`CampaignDeliveryLifecycle.php:50`, `:487`). Orphaned `pending` rows are never claimed, never fail, never alert and never appear in the overdue health check: a silent hazard (rules BR-65 and BR-66).
- **Refund before paid is lost, not retried (2.4 was wrong).** Only `orders/cancelled` throws to retry (`CampaignOrderCancelledHandler.php:53-55`); `refunds/create` arriving first cancels zero rows and is marked processed (rule BR-60).
- **Other code realities now stated:** delivery identity is the order line (`shopify_line_item_id` unique), quantity is ignored everywhere, the schedule is shared per order and 24x7 (`ShippingScheduleResolver.php:45`); a VIP line with no `campaign_products` row is dropped without a record (`CampaignOrderPaidHandler.php:136-138`), a missing customer email is `ignored('no_customer_email')` (`:59`), a missing template is a hard `failed` plus a page; the default email frame is promotional (SMS upsell, "special offers", `CampaignEmailMail.php:75-98`) and there is no unsubscribe link, header or suppression logic; `expediteOrder` sets one `scheduled_at` on every unclaimed unit of the order (`CampaignDeliveryLifecycle.php:263-276`), which would collapse any stagger.
- **Three new platform limits (primary sources, audit 2):** (a) Klaviyo `GET /api/events` does not accept custom metrics in the `metric_id` filter, so our own custom delivery events cannot be read back through it; (b) a Shopify Function does not receive metafield values over 10,000 bytes; (c) `__`-prefixed cart attributes are not readable through `/cart.js` or Liquid, so the embed cannot read back its own stamp. Folded into BR-03, BR-12, BR-71, BR-85 and V5-3.3.
- **ICO (read directly, audit 2):** a message with any promotional element is direct marketing in full; branding alone is not promotion. Folded into the email-classification decision (V5-2).
- **Limits of the audits themselves:** the sources audit read report lines 1-270 only and relied on search summaries for some rows (marked in its report); no dev store was available, so every behavioural question remains an experiment (V5-4).

**Changed or added sections:** header (precedence rule), changelog, V5-1 to V5-5 (new), 1.2 #5, 1.3 #2, 2.1, 2.4, 2.7 #15, 2.8, 3.6, Q1/Q10/Q15/Q18/Q23, 5.1 (capture protocol, tiers, Shop Pay), 5.2.2, 5.2.3, 5.2.4, 5.2.6, 5.2.8, 5.2.9 (#14), 5.6.2 (viii), 5.6.3 (#2, #15), 5.7 (B3), 5.8 (#2, #3), 5.9.6, 5.9.9, 5.9.12, 5.9.13, 6.3, 7.1, 7.6, 9 (total), 9.2/9.3 (renumbered into order), 9.2 flags. Funnel-side and handler line references refreshed to HEAD `f3dbb15` throughout (old numbers predate ADR 0031).

## Changelog / revision 4 (2026-12-02)

Revision 4 adds one owner requirement: **a single funnel or bundle can contain MORE THAN TWO products (N products, any number).** Earlier revisions used a P1 + P2 pair in examples. The rules were already written per product, but the examples, warning text, notification behaviour, scheduling and some code paths were not checked for N. Documentation only; no application code changed. Everything not listed here stands.

**Code facts for N (details in new 2.8, all file:line verified on 2026-12-02) [v5: the funnel limits in this block (1 to 20 items, total quantity at least 2, same product via two variants, 128 KB as the binding size) are superseded by ADR 0031 and the rewritten 2.8]**

- Today's funnel accepts **1 to 20 offer items** (`FunnelRequest.php:48`, drafts `FunnelDraftRequest.php:48`), each quantity 1-99 (`:50`), with a rule that the **total quantity is at least 2** (`FunnelService.php:151-153`) and that the **same variant cannot appear twice** (`:157-158`). The same *product* can appear twice through two different variants (no product-level uniqueness). A legacy Bundle holds up to 30 components (`config/bundles.php:80`, `app/Http/Requests/Bundles/BundleRequest.php:38`). So the existing app already supports N up to 20 (funnel) and 30 (bundle); there is no code that assumes exactly two.
- **Existing delivery code that breaks or degrades for N > 2:** (1) every unit of an order is given the **same** `scheduled_at` (`CampaignOrderPaidHandler.php:112-121`, reused for each line at `:126-189`) so N emails go to one customer in the same dispatcher tick with no spacing or per-customer limit (`CampaignDeliveryLifecycle.php:46-70`; no throttle exists in `app/Jobs/Campaign`); (2) one failure notification is queued **per failed line** (`:148-169`), so N failed lines send N admin emails; (3) identity is per line (`:149,173`), so two lines of the same product in one order become two identical emails; (4) the native-mode discount is built per discount *group*, with `minimumRequirement` equal to the group's summed quantity (`FunnelSyncService.php:72-141`), so with N items it does **not** mean "the whole bundle"; one discount is created per distinct (type, value) group and Shopify's per-store automatic-discount cap (code comment says about 25, `:233`, [U]) is reachable by a single N=20 funnel; (5) all active funnels are serialised into one JSON metafield (`FunnelSyncService.php:287-318`), which grows with N and has a 128 KB limit unless the app already stored JSON metafields before 2026-04-01 [V] (whether the Scott Bundles app qualifies for the larger limit is [U]).
- Verified **N-safe**: `bundleStock` is a min over all items (`FunnelService.php:350-363`); `fetchVariants` chunks by 100 (`BundleCatalogService.php:77`); `recordOrder` loops all lines and writes one row per (funnel, order) (`FunnelTrackingService.php:62-111`); the bundle component sync reads up to 50 components (`BundleSyncService.php:387`) which covers the 30 cap; the Function discount payload carries all N items (`FunnelSyncService.php:146-152`), but the Function code itself is in another repo, so its N > 2 behaviour is **[U]**.

**Shopify limits for N lines (new 3.6)**: Storefront `cartLinesAdd` accepts up to 250 lines per request [V]; `lineExpand` is capped at **150 expanded items per line** and an expanded item quantity of 2000 [V]; fixed bundles up to 30 components (rev 2 [V]); a `json` metafield is 128 KB [V]; the Ajax Cart reference states no limit on cart lines, line properties or attribute size [V absence]; a cart line cap of about 500 is reported only by community threads [LEAD]; Function instruction and input limits, order webhook payload size and per-store automatic-discount cap were **not found** in primary sources [U].

**Design changes (new 5.9 "Design for N, not 2", plus 6.4a, 7.1 additions, 9.2)**: invariants N-1 to N-10; **delivery-unit identity moved from line to product** (one email per product per order, extra lines of the same product become merged members); independent per-unit state with a **derived order-level aggregate** (`all_sent`, `partially_sent`, `held_missing_template`, `scheduled`, `needs_attention`); email volume control (deterministic stagger, per-customer minimum gap, no digest by default); aggregated admin notifications; batched coverage report and funnel-side advisor that lists **all** uncovered VIP members; N-aware late-edit diffs; attribution stamping on every line; N = 3, 5, 10 and boundary fixtures; critique entries for N-specific failure modes; roadmap delta of about +1.5-2 engineer-weeks. New open questions Q21-Q25, new requirement R11, new dev-store checks 13-15. Changed sections: 2.8 (new), 3.6 (new), 4.1, 4.2, 5.8 (pointer sentence), 5.9 (new), 6.4a (new), 5.2.3 (unit key note), 7.1, 9, 9.1, 9.2 (new), 10, 11.

## Changelog / revision 3 (2026-12-02)

Revision 3 closes two open items from revision 2 after the owner asked for the whole code to be checked and made one scoping decision. Documentation only; no application code changed. Everything else in revision 2 stands.

**Fact 1 (code-verified): there is no product-level default response body anywhere in the codebase.** This answers the revision-2 question "where does a product default body live today?" with "nowhere". The only product-level email data is the email **frame** on `UnlistedProduct` (`header_image`, `email_content`, `email_footer`, `app/Models/UnlistedProduct.php:15-17`), which the form itself calls "suggested defaults only" (`resources/views/admin/unlisted_products/_form.blade.php:28-30`), is prefilled once onto the campaign "Link a product" form and is **not** applied at send time. The reading text exists only in `campaign_product_responses.body`, reached through `CampaignProduct::response()` (`app/Models/CampaignProduct.php:40`), i.e. per campaign x product. A missing body is a hard failure today (`CampaignOrderPaidHandler.php:241-243`, `SendCampaignEmailJob.php:68-76`). The normal Reading flow builds a per-customer `ai_response` (`EmailReadingMail.php:56`) and has no static body, so it is not a usable fallback. Consequence: the "product default" step of the template chain **must be built**, and the new open item is who authors default bodies for existing VIP products (Q19). Changed: 2.1, 2.7 #14, 5.2.4 (new storage decision, today's failure path, optional auto-link), 5.2.7, 5.6.3, 5.6.4, 5.8 #5, 7.1, 7.5, 8, 8.1, 9, 9.1, 9.2, Q1/Q13/Q19/Q20.

**Fact 2 (owner decision): scoping rule.** P2 or P1 in a funnel or bundle may be a VIP reading, a normal reading or any other product, now or in future. New checks, guardrails and hard blocks apply **only to VIP campaign-flow products** (`is_vip = true` and no automation-enabled `EmailReadingProduct` row). Every other product is never blocked, and funnels or bundles containing it are never warned about; each is handled by its own flow (normal readings by `ReadingOrderPaidHandler.php`). `is_vip` alone does not separate the flows because the Reading handler also filters `is_vip` (`ReadingOrderPaidHandler.php:217`); the discriminator is the automation row (existing R-FLOW-ISOLATION, `CampaignOrderPaidHandler.php:140-146`). Routing is decided at order time and snapshotted, so a later class change affects only later orders (new 5.2.10). The revision-2 blocking question Q1 ("is P2 Reading or Campaign flow?") is **closed by this rule**. Changed: executive summary 1.2, 4.1 (R10), 5.2.2, 5.2.6 (R-SCOPE), 5.2.9, new 5.2.10, 5.6.1 (I-9), 5.6.2 (viii), 5.6.3, 5.6.4, 5.6.6, 5.7 (B6), 6.3, 7.6, 9.1.

## Changelog / revision 2 (2026-12-02)

Revision 2 follows a design review with the owner. Two rev-1 rules were rejected and are **withdrawn**; the rest of the front-half rebuild (PDP link, capture, click ledger, tiered attribution) stands.

**Withdrawn / replaced**

| Rev-1 statement | Why it is wrong | Replaced by |
|---|---|---|
| "An unlinked product in a bundle gets nothing from the campaign" (old 1.2 #4, 5.2 R-ELIG, R-NO-WAIT, scenario table) | A paid VIP reading must always be delivered. Tying delivery to a campaign link recreates the deadlock in a different place: P2 is paid for and silently not delivered. | Delivery eligibility is **product-level** (VIP registry). The campaign link only selects the template variant (new 5.2). |
| R-PARENT-WINS / "one email per bundle" (old 5.2 R-PARENT-WINS, R-ONE-EMAIL, Q10) | The bundle must never be what decides email. One email per VIP product purchased. | One delivery unit per VIP product line. The only suppression is a native-bundle component covered by a VIP **parent** (registry-driven, visible, reversible; new 5.2.3). |
| "Template is always the matched campaign_products row; no cross-product borrowing; evergreen fallback off by default" (old R-TEMPLATE) | With product-level eligibility a unit may have no (campaign, product) row. | Four-step template chain resolved **at send time**: campaign body, product default, generic default, hold (new 5.2.4). |
| Attribution decision per delivery unit (old 5.3, 7.1) | Evidence (what the customer clicked) is an order fact; mapping it to a unit is a send-time choice among frozen evidence. | Per-order evidence, frozen; unit-to-campaign mapping evaluated at claim time (new 5.2.5, 7.1). |

**New in this revision**

1. **5.2 rewritten** around the per-product rule: unit model, routing table (Reading flow / Campaign flow / none), native-bundle decision rule, template chain, per-unit state machine, idempotency key, refunds, fulfilment, quantity. Dependent places updated: scenario table, rules, data model (7), state machines, edge-case matrix, roadmap (9), open questions (4.2), executive summary (1).
2. **5.6 (new): late-binding deep dive.** Funnels or campaign links created, edited, disabled or expired after a campaign is live. Invariants, a hard-block / confirm / warning decision table, a campaign readiness and coverage report, bidirectional hooks, a scheduled audit, and release of held deliveries.
3. **5.7 (new): bundle-app changes.** The Scott Bundles backend was read in this repo. Concrete changes with effort, risk, required vs nice-to-have and file:line. Key discoveries are listed below.
4. **5.8 (new): design critique.** Five most likely production failures and mitigations.
5. **Primary-source re-verification (3.x, 10, 11)** with dates. Closed or narrowed: native bundles have **no parent order line** and `line_item_groups[].id` matches `sales_line_item_group_id` (staff statement, still [LEAD]); line-property propagation to components is **unstable** (propagated and reverted in 2025, reported again 2026-02), so it must never be a carrier; private cart attributes are documented as visible on the order (narrows the cart-attribute [U]); Shopify API 2026-10 is still the latest stable and 2027-01 is the release candidate; Klaviyo click tracking can be disabled per recipient, so the Klaviyo-click tier has a structural blind spot.

**Code discoveries that changed the design** (all in this repo, cited in the body)

- The VIP registry is built from `status:unlisted` products only (`app/GraphQL/admin/products/list_unlisted.graphql:2`), refreshed hourly (`routes/console.php:76-79`). A VIP-tagged product that is ACTIVE (listed) is not in the registry and cannot be linked to a campaign.
- There is **no product-level email body** today. `unlisted_products` keeps only header image, content and footer as prefill defaults (`CampaignProductController.php:274-285`); the body lives only on `campaign_product_responses`. A "product default body" must be introduced (5.2.4). (Rev 3: confirmed across the whole codebase, there is no product-level body anywhere.)
- The Reading flow is personalised and routes by `email_reading_products`; a VIP-tagged product that is also an automation-enabled Reading Product is refused (`CampaignOrderPaidHandler.php:140-146`). Whether P2 is a Reading-flow product or an unlisted VIP product decides which flow serves it (open question Q1, blocking in rev 2; **closed in rev 3** by the scoping rule in 5.2.2/5.2.10: guardrails touch only VIP campaign-flow products).
- Funnel save deletes and recreates every `funnel_items` row (`FunnelService.php:399`), so funnel item ids are not stable; nothing durable may key on them.
- Funnel offer items reject native Scott bundle products (`FunnelService.php:78`, tag `scott-bundle`, `BundleCatalogService.php:175-178`). If P1 appears as an offer item it is a plain product from the app's point of view. Whether P1 is a Shopify-native bundle remains [U].
- `campaign_deliveries.campaign_product_id` is `nullOnDelete` (`2026_07_17_120000_create_campaign_deliveries_table.php:15-18`) while the response is `cascadeOnDelete` (`2026_07_17_090000_create_campaign_email_tables.php:38-42`). Unlinking a product today silently orphans pending deliveries; ~~the send job then fails them (`SendCampaignEmailJob.php:68-75`)~~ **[v5: wrong. The dispatcher skips rows with a null pairing (`CampaignDeliveryLifecycle.php:50`, `:487`), so they are never claimed, never fail and never alert; BR-65, BR-66]**. The guardrails in 5.6 close this.
- The email body is already read **live at send time** (`CampaignEmailMail.php:52`, `SendCampaignEmailJob.php:78-81`). Resolving the template late is therefore consistent with the current design, not a new pattern.

---

## V5-1. Final business rules (v5)

This is the authoritative business contract. It is self-contained: a reader needs nothing else to know what the system must do for the customer, the business and the admin. It states business behaviour only (no implementation steps, estimates or code). Evidence markers are as defined at the top of this document.

How to read it: each rule has an id (`BR-nn`), a status and, in V5-2, a confirmation note. Status: **DECIDED** = decided by the owner so far (requirement R1-R11, the rev 2-3 owner decisions, or ADR 0031); **RECOMMENDED-DEFAULT** = proposed, needs client confirmation; **BLOCKING-OPEN** = the affected part cannot be built (or cannot go live) until the client answers.

Terms: a **unit** is one email owed (5.2.1, identity per BR-36). A **VIP campaign-flow product** has the `vip` tag and no automation-enabled Reading row. **Held** is defined in BR-48. **Evidence** is the list of valid clicks found for an order. The **ledger** is the server-side click record (BR-02). **Product default** is the product-level body that does not exist in code today (5.2.4).

### A. Links, tokens and click evidence

| ID | Rule | Status |
|---|---|---|
| BR-01 | **Link form.** Every Klaviyo button for a campaign product links to the product page (PDP) with one opaque token parameter `vc`: one token per (campaign, product) pairing, never the human campaign key. The token is static, identical for every recipient, because Klaviyo has no documented per-recipient value or campaign-id template variable [V-help, absence]. A click therefore proves "someone clicked token T", never "this customer clicked". Klaviyo UTM parameters are reporting-only and never select a body. The admin link builder produces one canonical URL per pairing; a campaign discount link (`/discount/CODE?redirect=`) is not an attribution carrier unless that URL also carries `vc`. | DECIDED |
| BR-02 | **Click record (the ledger).** Every landing with a well-formed `vc` writes one server-side ledger row: token, click timestamp, campaign status at click, bot flag, consent state and, only if consent allows (BR-09), a visitor id. The ledger is the single authority for when a click happened and which campaign and product the token belonged to. Cart attributes and line properties are carriers that point at the ledger; on their own they are hints, not evidence. | RECOMMENDED-DEFAULT |
| BR-03 | **Carrier format and TTL enforceability.** The cart carries an ordered list of `{token, timestamp}` entries (most recent last, at most 10), not one token per product. An entry with no timestamp, a timestamp older than the TTL (BR-04), a timestamp after the order, or a token the ledger does not know is ignored. This replaces the rev 1-4 `{product_id: token}` map, which could not enforce the TTL and let a second click overwrite the first. | RECOMMENDED-DEFAULT |
| BR-04 | **TTL.** A click is valid evidence for 14 days from its timestamp, and the order must be placed after the click. The value is a per-campaign setting. The default is below the 30 days marketing may ask for because Safari erases script-written storage after 7 idle days [V] and long-lived stamps linger on the cart. | RECOMMENDED-DEFAULT |
| BR-05 | **Click policy (first versus last).** Per product, the most recent valid click wins (last click). First click is never used to choose a body. Earlier valid clicks stay in the ledger and in the order's evidence list for reporting. A customer who clicks campaign A and later campaign B for the same product gets B's body if B links that product. | RECOMMENDED-DEFAULT |
| BR-06 | **Campaign state at click time (stale, paused, ended, revoked, deleted).** A click made while the campaign is active, and before any `ends_at`, stays valid until the TTL even if the campaign is later paused, completed or archived. A click made while the campaign is draft, paused, completed or archived, after `ends_at`, or on a revoked token is stored as `inactive_click` and is never evidence. A token of a deleted campaign resolves to nothing. Pausing therefore means "stop crediting new clicks" and never stops a send (BR-67). | RECOMMENDED-DEFAULT |
| BR-07 | **Bots, scanners and forwarded links.** Link scanners and mail-privacy pre-fetch may click a link. Klaviyo classifies recorded bot clicks [V-help]; whether a scanner click reaches our ledger is untested [U]. Ledger rows flagged as bot are never evidence. A forwarded or publicly posted link cannot be prevented: its clicks are valid anonymous clicks, reported as click-linked and never as recipient-verified. Only the Klaviyo profile lookup (T4) ties a click to the buyer's email. A click alone never creates a delivery; only a paid order does. | RECOMMENDED-DEFAULT |
| BR-08 | **Purchase without a token.** A product-page visit or purchase without a valid token is unattributed and the VIP product still gets its product default email. No attribution state ever fails or blocks an order. | DECIDED |
| BR-09 | **Consent for browser-side storage.** Browser-side storage of the token or a visitor id happens only when Shopify's Customer Privacy API allows analytics or marketing processing (`analyticsProcessingAllowed()` or `marketingAllowed()` [V]). Where consent is required and declined, nothing is stored and no pixel echo is sent; the server records the click without a visitor id; attribution then relies on the Klaviyo lookup or admin repair, otherwise the product default. Delivery is never affected. The ICO treats individual-level use of stored identifiers narrowly and consent is the safer route [V partial, audit 2]. Research, not legal advice; a legal read is needed before go-live. | RECOMMENDED-DEFAULT |
| BR-10 | **Accelerated checkout (Shop Pay, Apple Pay, Google Pay, Buy it now).** These buttons do not support cart attributes [V-help]; whether line properties survive them is untested [U]. v1 does not hide them. The loss only changes which body is sent, never whether an email is sent, and hiding a payment method costs sales for a content variant. This reverses the rev 1-4 recommendation. After the pilot the business may revisit it if the unattributed share on PDP-origin orders is unacceptable. | RECOMMENDED-DEFAULT |
| BR-11 | **Expected loss modes and the undercount.** In-app browsers with separate storage, private mode, cleared storage, cross-device purchases and declined consent all produce unattributed orders. This is normal and is accepted: campaign reporting undercounts. Cross-device is attributed only if the Klaviyo lookup (T4) is proven to work [U]; otherwise those orders get the product default and are unattributed. An unattributed-rate baseline with an alarm threshold is agreed at pilot (BR-87). | RECOMMENDED-DEFAULT |
| BR-12 | **What the storefront may claim.** The embed can confirm only that the ledger accepted a click. It cannot read back a `__`-prefixed cart attribute (hidden from `/cart.js` and Liquid [V]), so whether a stamp reached the cart, checkout or order is knowable only from the order itself. Nothing may show "attributed" to a shopper or admin until an order carries the evidence. Whether a `__` attribute can be written from `/cart/update.js` is untested [U]; if not, a normal-named attribute is used and the ledger stays authoritative. | RECOMMENDED-DEFAULT |

### B. Attribution tiers and conflict resolution

| ID | Rule | Status |
|---|---|---|
| BR-13 | **Evidence tiers.** Evidence sources, in order of trust: T1 order cart attribute entries validated against the ledger; T2 line property `_vc` (or legacy `_campaign_key`); T2L ledger join by cart token or visitor id to clicks inside the TTL (new: in rev 1-4 the ledger had no consumer); T3 web-pixel `checkout_completed` echo (best-effort, consent-gated, fires once and can fail to fire [V]); T4 Klaviyo Clicked Email for the buyer's email (inferred; blind where click tracking is off for that recipient [V-help]; whether the URL and campaign fields exist is untested [U]); T4J Shopify `customerJourneySummary.lastVisit` landing page and UTMs (candidate, unproven: `landingPage` may not keep the query string [U], and the summary can be not ready when the webhook arrives [V]); T5 admin repair (ADR 0005). | RECOMMENDED-DEFAULT |
| BR-14 | **Conflict resolution and per-unit selection.** Evidence from all tiers is merged into one list per order. Each unit then selects its campaign: (1) a valid click on this product's own token (`explicit_click`); else (2) the most recent click on a campaign that currently links this product with a usable body (`linked_click`); else (3) the most recent click on any campaign, for reporting only, with the product default body (`ambient`); else (4) none. Ties are broken by click timestamp, never by tier. A body from a campaign with no evidence on the order is never used. | DECIDED |
| BR-15 | **Inferred evidence.** T4 and T4J evidence is `inferred`. It selects a body only when no T1, T2, T2L or T3 evidence exists, exactly one candidate campaign remains, and the click is inside the TTL. It is excluded from headline revenue (BR-83) until an admin confirms it. | RECOMMENDED-DEFAULT |
| BR-16 | **Freezing and late evidence.** Evidence is frozen per order when the order is first processed. Late evidence (T3, T4, T4J, admin repair) may add a new versioned record only until the unit is claimed. After claim or send no unit is re-attributed. | DECIDED |
| BR-17 | **Legacy key evidence.** A line carrying `_campaign_key` is explicit-click evidence for that product (it was a link to that product's checkout) and is honoured for as long as BR-78 keeps the legacy link alive. | DECIDED |
| BR-18 | **Delivery never depends on attribution.** Missing, invalid, inferred, conflicting or late evidence never blocks, delays or fails a delivery. It can change only which body is chosen and which reporting bucket the unit falls into. | DECIDED |

### C. Order eligibility

| ID | Rule | Status |
|---|---|---|
| BR-19 | **Paid orders only; missed webhooks.** A unit is created only when an order is paid. An order in pending payment (bank transfer, COD or manual payment, authorise-only) produces nothing until paid; the order-created event never creates units. Which event fires when a manual payment is marked paid is untested [U]. A paid order whose webhook never arrives is found by a periodic reconciliation (every 15 minutes over the last 48 hours) and by a daily check that compares paid VIP lines in Shopify with units; a daily check also confirms the webhook subscriptions still exist (Shopify deletes a subscription after 8 failed retries over 4 hours [V]). | RECOMMENDED-DEFAULT |
| BR-20 | **Live order check before every send.** Immediately before a unit is claimed for sending, the order's current state is read from Shopify and not only from stored webhooks. A send is allowed only if the order is not cancelled, refunds do not cover this unit (BR-59), financial status is still paid or partially paid, the order is not on fraud or merchant hold, and no dispute is open. If the read cannot complete the unit stays pending and is retried; if the state stays unverifiable for 24 hours past due the unit becomes held (BR-48) and escalates. Today cancel and refund protection depends entirely on webhooks arriving (audit 1 and 3). Whether each of these states can be read with the app's scopes is untested [U] (experiment E-7). | RECOMMENDED-DEFAULT |
| BR-21 | **Outcomes of the live check.** Cancelled or fully refunded: the unit is cancelled. On hold (fraud analysis or merchant hold): the unit is held with reason `order_hold`, re-checked each cycle, subject to BR-49; the email is irreversible so it is not sent while the order is held. Open dispute or chargeback: the unit is held with reason `dispute` until an admin decides to send or withhold (default: withhold). Unverifiable: BR-20. | RECOMMENDED-DEFAULT |
| BR-22 | **Order sources: test, draft, POS, staff, exchange.** Test orders (`test: true`) create no unit unless the email is on the test allowlist and never page an admin. Draft, POS, API and staff-created orders create units like any paid order, except sources on an admin exclusion list (for example comp or replacement orders); an admin can suppress a unit for one order. Orders created by an exchange sit on the exclusion list if exchanges exist [U whether any]. | RECOMMENDED-DEFAULT |
| BR-23 | **B2B and wholesale.** No special handling: wholesale orders behave like any other paid order. If wholesale buyers purchase readings a separate rule is needed. | RECOMMENDED-DEFAULT |
| BR-24 | **Missing recipient email.** A paid VIP line whose order has no usable email (order email, then contact email, then customer email) becomes held with reason `no_email` and an admin work item. It is never silently ignored; today it is `ignored('no_customer_email')` (`CampaignOrderPaidHandler.php:59`). | RECOMMENDED-DEFAULT |
| BR-25 | **Test allowlist in production.** The test allowlist is a pre-launch tool. While it is set, orders not on it are recorded with a reason and a daily finding says "allowlist active", so it cannot silently suppress every delivery in production (today it does, `CampaignOrderPaidHandler.php:49-54`). | RECOMMENDED-DEFAULT |
| BR-26 | **Fulfilment honesty.** A unit is marked fulfilled only when Shopify confirms the fulfilment of its lines or that they were already fulfilled. A cancelled or refunded line is never marked fulfilled (today `fulfilled_at` is stamped even when nothing was open, `MarkCampaignOrderFulfilledJob.php:66`, audit 3). | RECOMMENDED-DEFAULT |

### D. Product classification

| ID | Rule | Status |
|---|---|---|
| BR-27 | **Classes.** Each line is classified once, by its own product. (a) VIP campaign-flow (vip tag and no automation-enabled Reading row): gets a unit. (b) Reading flow (automation-enabled Reading product, not vip-tagged): served by the Reading flow and ignored here. (c) Ambiguous (both): BR-28. (d) Other: no unit, no check, no warning, no block. Guardrails, warnings, findings and blocks apply only to class (a). A vip tag alone on an automation-enabled Reading product makes the Reading handler refuse it (`ReadingOrderPaidHandler.php:129-152`, audit 3), so the earlier statement that a vip-tagged Reading product is simply Reading flow is wrong. | DECIDED |
| BR-28 | **Ambiguous product.** Never silently dropped. A paid ambiguous line produces one held work item per order (not one per line) and one admin alert; the product is blocked at link time. The Reading handler's own refusal (a failed row and its own page) belongs to the Reading flow and is unchanged (ADR 0001), so one ambiguous order can produce two alerts in total. The cure is to fix the registration, which the registry finding flags before any order. This replaces the rev 2-4 text that left the order `failed` with one alert per line. | RECOMMENDED-DEFAULT |
| BR-29 | **Registry scope and freshness.** The VIP registry contains every product carrying the `vip` tag in any status (active, unlisted, draft, archived); membership never depends on publication. Today it holds only `status:unlisted` products refreshed hourly (`list_unlisted.graphql:2`, `routes/console.php:76-79`), and a product that leaves unlisted is never updated again (audit 3). Classification uses a live Shopify lookup, with the result persisted, whenever the product id is absent from the registry, or its row is older than 60 minutes, or its cached flag is false while the line carries campaign evidence or a funnel property. A paid VIP line is never classed non-VIP because of registry lag. | RECOMMENDED-DEFAULT |
| BR-30 | **Removing the vip tag.** Removing the tag is not a supported way to take a reading off sale; status or availability is. If a product loses the tag while it has a campaign link, an open unit, a paid order in the last 30 days or a place in a live funnel, a CRITICAL finding is raised. This replaces the rev 3 narrowing that dropped the funnel trigger: the product is still being sold, now silently without an email. New orders of an un-tagged product get no email; existing units still send. | RECOMMENDED-DEFAULT |
| BR-31 | **Reclassification after an order.** The class is decided at order time and snapshotted per order. A later class change affects only later orders. Tagging a product vip afterwards never retro-delivers past orders. A sweep acts only on lines whose live lookup was inconclusive; admin `rederive` is the explicit per-order override. | DECIDED |
| BR-32 | **One body per product.** The template is per product (and campaign), not per variant: all variants of a VIP product share one body. If variants need different reading text (for example 1 versus 3 questions) v1 cannot express it. | RECOMMENDED-DEFAULT |
| BR-33 | **Subscriptions and selling plans.** A VIP campaign-flow product sold with a selling plan is unsupported in v1: every renewal is a new paid order and would repeat the email. A paid line with a selling plan creates no unit and raises a finding. Shopify bundles cannot carry selling plans [V-help]. | RECOMMENDED-DEFAULT |
| BR-34 | **Free and zero-price lines.** A zero-price VIP line (gift or free item) creates a unit like any other, flagged `free_item`, delivered by default and excluded from revenue. | RECOMMENDED-DEFAULT |
| BR-35 | **Product changed after the order.** If the product is renamed, unpublished, archived or deleted after the order, the unit still sends from stored ids and bodies; a finding records that the PDP link is dead. | DECIDED |

### E. Delivery-unit identity

| ID | Rule | Status |
|---|---|---|
| BR-36 | **Identity: one unit per product per order.** One delivery unit per distinct VIP campaign-flow product per order, keyed by (order, product). All lines of that product in the order are members of the unit. Funnel item ids, line position, funnel id and the number of lines never enter the key. This replaces today's line-level identity (`shopify_line_item_id` unique; two lines of one product give two emails today, audit 3) and supersedes the `line:{id}` keys in rev 1-3 text. | DECIDED |
| BR-37 | **Quantity.** Quantity does not multiply emails: quantity 3 of one reading is one email. Quantity is stored, and a unit with quantity above 1 is flagged for admin review because it may be a gift (BR-74). The body cannot state the quantity: it is static HTML without per-customer placeholders (audit 3). | RECOMMENDED-DEFAULT |
| BR-38 | **Same product more than once in one order.** Two variants, two lines or two funnels of the same product give one unit and one email; all lines are members and are fulfilled together. | RECOMMENDED-DEFAULT |
| BR-39 | **Repeat purchase across orders.** Each paid order delivers its own email, even for the same customer and product (the customer paid twice). A second order for the same email and product within 30 days is flagged `repeat_purchase` for the admin and not withheld, so an accidental double buy can be refunded by choice. | RECOMMENDED-DEFAULT |
| BR-40 | **Number of products.** No rule contains a fixed N. The practical funnel size is set on the funnel side (BR-71). Above 30 units in one order a finding is raised and the stagger widens; the order is never refused. | DECIDED |
| BR-41 | **Native bundles: components by default, parent by opt-in.** The owner rule is one email per VIP product and never per bundle, so a Shopify-native bundle is handled in `components` mode by default: one unit per VIP component product. A parent-level unit (one email for the parent, components marked covered) exists only as an explicit per-bundle opt-in by an admin with owner sign-off, visible and reversible. Non-VIP components are never units and are never fulfilled by the middleware. If the PDP product is not a native bundle (funnel lines are plain lines) the rule is moot; experiment E-2 settles that. This reverses the rev 2-4 `parent` default. | DECIDED |
| BR-42 | **Fulfilment per unit.** After a unit is sent, all of its member lines are fulfilled in one fulfilment with `notify_customer=false`. Lines of non-campaign products are never touched, so an order can show partially fulfilled while the warehouse item is open. The middleware does not fulfil the whole order even when only non-shippable lines remain; whether it should is a warehouse question. Whether single native-bundle component lines can be fulfilled is untested [U]. For a parent-mode unit only the covered VIP lines are fulfilled. | RECOMMENDED-DEFAULT |

### F. Templates, held queue and launch

| ID | Rule | Status |
|---|---|---|
| BR-43 | **Template chain.** Three steps, resolved per unit: (1) the campaign body for the selected campaign and product; (2) the product's default body; (3) held. There is no generic fourth step: `generic_default` and the `delivery.generic_default.enabled` flag are removed from the design and not offered in the admin. | DECIDED |
| BR-44 | **What counts as a usable body.** A body is present only if, after stripping HTML, it holds at least one full paragraph of reading text (recommended minimum 200 visible characters), is not only placeholder or frame text, has passed the existing Generation Validation and has been approved by the content owner. AI drafts are drafts until approved. An empty, whitespace-only or unapproved body is treated as missing. | RECOMMENDED-DEFAULT |
| BR-45 | **When the chain runs, and what is kept.** The chain runs at claim time and again just before sending, using the body live at that moment: a customer receives the latest approved body, not the body at purchase. Every sent email stores a snapshot of what was sent (rendered body or its hash, body revision, template source, selected campaign, attribution basis) so a dispute can show the exact text, and body edits keep a revision history. A product default added later releases held units automatically. A sent email is never resent automatically; a manual "resend with campaign body" exists (Q14: default no). | RECOMMENDED-DEFAULT |
| BR-46 | **Frame and footer source.** One email has one frame (header image, intro, footer), taken from the same row as the body that is sent: the campaign row for `campaign_specific`, the product default row for `product_default`. The `UnlistedProduct` frame fields are prefill only and are never read when sending; campaign saves write back to them last-write-wins and that has no effect on sent emails. The footer content is governed by BR-76; under the recommended neutral footer every email of one order carries the same footer. | RECOMMENDED-DEFAULT |
| BR-47 | **No per-campaign hold policy in v1.** The rev 2-4 per-campaign `fallback_policy = hold` is not offered; the chain in BR-43 applies to every campaign. Time-limited offer wording must not sit in a body that can be sent as a default. A campaign that must never fall back to the default is a later per-campaign setting and, if added, its holds follow BR-49. | RECOMMENDED-DEFAULT |
| BR-48 | **What held means.** A held unit is a paid, valid order whose email cannot be sent yet; its line stays open in Shopify (unfulfilled). Reasons: `no_template`, `no_email`, `order_hold`, `dispute`, `ambiguous`, `pending_resolution`, `unverifiable_state`, `bounced`, `admin_hold`. Held is never `failed`, never silent and never counted as sent. Every held unit appears in the in-app queue with its reason and age and is released automatically when its cause clears. | DECIDED |
| BR-49 | **Hold SLA and escalation.** Standard delivery is 3-7 days after payment. Escalation 1: 24 hours before the unit's due time, one aggregated message per order through the existing failure notification (not a pager). Hard SLA: 10 days after payment the order is `needs_attention`, a daily aggregated reminder repeats until resolved, and an admin must send, refund or contact the customer. No customer email is sent automatically in v1; the admin contacts the customer from the Shopify order. | RECOMMENDED-DEFAULT |
| BR-50 | **Owner of the held and findings queues.** The held queue and the findings queue have a named owner and a deputy, a working-hours coverage statement and a destination mailbox, recorded in the sign-off (Q17). Without an owner the queue is the normal launch path (every VIP product starts without a default) and paid customers wait. | BLOCKING-OPEN |
| BR-51 | **Launch gate: default bodies.** Before go-live, 100 percent of VIP campaign-flow products that are linked to any active or draft campaign, or appear in any live funnel or bundle, have an approved product default body (BR-44). No product default exists anywhere in the code today (confirmed in rev 3), so every product starts as missing. The shadow-mode list of lines the old handler ignored is the work list. | BLOCKING-OPEN |

### G. Send timing and volume

| ID | Rule | Status |
|---|---|---|
| BR-52 | **Base schedule and sending window.** Keep the existing rule: base send time is a uniform random moment 3-7 days after payment (1-24 hours with a same-day upgrade). The base is then moved to the next 08:00-20:00 window in Europe/London (shop time; the customer's timezone is unknown). Same-day sends are not moved. Today a send can happen at any hour (`ShippingScheduleResolver.php:45`). | RECOMMENDED-DEFAULT |
| BR-53 | **Same-day upgrade with several units.** A same-day upgrade pulls forward the base of every unclaimed unit of the order; the stagger (BR-54) is then recomputed from the new base. Today `expediteOrder` writes one identical time to every unclaimed unit (`CampaignDeliveryLifecycle.php:263-276`), which would erase any stagger. | RECOMMENDED-DEFAULT |
| BR-54 | **Order and spacing of N emails.** Units of one order are released in the order their products first appear in the order's line items, `gap` minutes apart (default 10, range 0-60). Delivery never reads funnel or role properties (`_zb_*`); those serve analytics only. This resolves the rev 4 conflict between "anchor first" ordering and the rule that delivery never reads funnels. | RECOMMENDED-DEFAULT |
| BR-55 | **Per-customer minimum gap.** No two emails to the same normalised address are sent less than 5 minutes apart, across orders. A unit skipped for the gap is retried; its total deferral is bounded to 60 minutes, after which it sends regardless, so repeated orders cannot starve a unit. | RECOMMENDED-DEFAULT |
| BR-56 | **Email volume per customer.** One email per VIP product (owner rule, Q22). No digest in v1. Subjects are distinct per product and the sender is consistent. Emails per customer per hour are monitored, and a finding is raised when one order yields more than 5 emails (configurable). | RECOMMENDED-DEFAULT |
| BR-57 | **Sending capacity.** Expected send volume (orders times average units, including peaks such as Black Friday) is checked against the sending provider's daily and per-minute limits before go-live and before each peak. The limit that applies to the Google SMTP relay used today is unverified [U]. Near the limit sends are throttled and delayed, never dropped. | RECOMMENDED-DEFAULT |

### H. Refunds, cancellations, returns and edits

| ID | Rule | Status |
|---|---|---|
| BR-58 | **Cancelled order.** Every unit not yet sent (pending, held, covered) is cancelled. A unit already `sending` cannot be stopped and is recorded as `cancelled_during_send`. A sent unit stays sent. | DECIDED |
| BR-59 | **Refund per unit.** A unit is cancelled only when the refunded quantity covers all quantity of all its member lines. A money-only refund (goodwill, shipping, adjustment) is recorded and never cancels a reading. A partial-quantity refund of a quantity above 1 line is recorded, not cancelled (today it cancels the whole delivery because only line ids are read, `CampaignOrderCancelledHandler.php:98-109`). A refund of one product among N cancels only that unit. | RECOMMENDED-DEFAULT |
| BR-60 | **Refund or cancel before paid.** A refund, cancel or edit that arrives before the paid event is not lost: it is recorded against the order and applied when units are created (refunded lines are created cancelled), and BR-20 is the backstop. Today `refunds/create` before `orders/paid` is dropped (audit 3). | RECOMMENDED-DEFAULT |
| BR-61 | **Refund or cancellation after the email is sent.** Recorded (`cancelled_after_sent`, `refunded_after_sent`); nothing is unsent and fulfilment stays. The customer keeps the reading. Scott confirms this "no unsend" policy. | RECOMMENDED-DEFAULT |
| BR-62 | **Returns and exchanges.** A return or an exchange of a digital reading does not unsend or cancel a unit. A replacement order created by an exchange follows BR-22. | RECOMMENDED-DEFAULT |
| BR-63 | **Order edits.** Removing a VIP line through an order edit cancels its unit if unsent and the removed quantity covers the unit. Adding a VIP line after payment creates a unit when the edit is seen. Shopify bundles cannot be added during an edit [V-help, search summary]. | RECOMMENDED-DEFAULT |
| BR-64 | **Several refunds on one order.** Refunds accumulate: a unit is cancelled when the cumulative refunded quantity of its member lines reaches full coverage, whichever refund event completes it. | RECOMMENDED-DEFAULT |

### I. Campaign, link and funnel lifecycle

| ID | Rule | Status |
|---|---|---|
| BR-65 | **Unlinking with pending units.** A pending unit belongs to its product, not to the campaign link row. Unlinking a (campaign, product) pair that unsent units selected is blocked if the product has no default body, and needs a typed acknowledgement showing the count if it has one. A unit is never left pointing at nothing: after an unlink it re-resolves to the product default or becomes held and visible. This resolves the hazard that today an unlink leaves pending rows with a null `campaign_product_id` that `dispatchDue` and `overdueCount` skip forever (`CampaignDeliveryLifecycle.php:50`, `:487`; `CampaignProductController::destroy` has no guard). | DECIDED |
| BR-66 | **No invisible unit.** Every non-terminal unit is visible in exactly one queue (scheduled, due, held or overdue). A unit that no process can claim and no queue shows is a defect: an hourly check raises a CRITICAL finding for any pending unit that cannot be claimed or is more than an hour past due. Before go-live every existing pending row with a null campaign pairing (left by past unlinks) is listed and resolved. | RECOMMENDED-DEFAULT |
| BR-67 | **Pause.** Pausing a campaign stops crediting new clicks (BR-06). It does not stop, delay or cancel any queued email. Stopping sends is a separate explicit admin action ("hold this campaign's unsent deliveries") that moves units to held with reason `admin_hold` and is subject to BR-49. | RECOMMENDED-DEFAULT |
| BR-68 | **End, complete, archive, delete.** Completed and archived campaigns keep supplying bodies for units that selected them. Deleting a campaign is blocked while any unit that selected it is not terminal (offer pause or archive); once all are terminal, deletion is allowed because each sent email has its own snapshot (BR-45). Campaign status is checked only at order time today and nothing re-checks it at send time (audit 3); this rule keeps that. | RECOMMENDED-DEFAULT |
| BR-69 | **Status versus dates.** `status` is the control. An optional `starts_at` and `ends_at` bound click crediting only. If `ends_at` has passed the campaign is treated as completed for new clicks whatever its status. | RECOMMENDED-DEFAULT |
| BR-70 | **Funnels, bundles and links changed after a campaign is live.** They never gate or alter delivery eligibility: a funnel or bundle never decides whether an email is sent. Deleting, disabling, repricing or editing a funnel changes nothing for existing units. Warnings (never blocks) concern only VIP campaign-flow members; the campaign module may block or confirm only its own actions (link, unlink, activate, delete). Items already in carts are ordinary lines and are delivered normally. | DECIDED |
| BR-71 | **Funnel-side limits (ADR 0031).** A funnel needs at least 2 distinct products and has at most 20 products and 100 variants; its Discount Function config must be at most 10,000 bytes, enforced on save and on sync, because Shopify gives a Function no metafield value over 10,000 bytes [V] (the earlier 128 KB figure is only the storage limit). In practice the byte cap, not 20, bounds the product count and must be tested per funnel. A single product at quantity 2 is no longer a valid funnel. `dropdown` mode shows one line per product and `separate` mode one line per variant (the default); in both modes delivery is one unit per product (BR-36, BR-38). Funnel item ids are not stable, so nothing durable keys on them. | DECIDED |
| BR-72 | **Funnels that cannot be evaluated.** Funnels triggered by all products, cart value, collections or tags make every VIP product a potential companion, and coverage cannot be computed for them. They appear in the coverage report as an explicit "cannot verify" row, never as a silent pass. | RECOMMENDED-DEFAULT |
| BR-73 | **Coverage vocabulary and wording.** Per VIP campaign-flow product: `campaign_specific` (a body for the campaign) is ok; `product_default` is information (the default will be sent); `MISSING` (no body anywhere) is high on an active campaign. "Uncovered" means no campaign-specific body. The warning and confirmation wording shown to admins is signed off by the client. | RECOMMENDED-DEFAULT |

### J. Recipient and email classification

| ID | Rule | Status |
|---|---|---|
| BR-74 | **Recipient.** The email goes to the purchaser's order email. Readings are not personalised, so a gift reading is received by the buyer. There is no "deliver to" field in v1. If Scott sells readings as gifts a recipient field is a new decision (the quantity flag in BR-37 is the hint). | RECOMMENDED-DEFAULT |
| BR-75 | **Bounce and invalid email.** `sent` means the mail server accepted the message, not that it arrived (Delivery Proof is SMTP acceptance, ADR 0026). A later bounce or complaint marks the unit `bounced`, puts it in the held queue with an admin work item; the admin contacts the buyer through the Shopify order and can resend to a corrected address. Fulfilment already done stays done. Whether bounces can be received (a bounce mailbox or provider webhook) is untested [U]. | RECOMMENDED-DEFAULT |
| BR-76 | **Email classification: service versus marketing.** The delivery email is treated as a service message for the product the customer paid for and carries no promotional element. The default footer (premium SMS upsell, "special offers", Instagram promotion, charity message, `CampaignEmailMail.php:75-98`) is removed from delivery emails and replaced by a neutral footer (brand name, a sentence on why the customer received the email, a contact route). Any promotion goes into a separate marketing email to consented profiles. Analysis and options in V5-2.2. Research, not legal advice. | BLOCKING-OPEN |
| BR-77 | **Open-tracking pixel.** The open-tracking pixel is not a delivery requirement: Delivery Proof is the SMTP acceptance record. Under the recommended service classification the pixel is switched off until legal confirms it is acceptable without consent (storage and access rules may reach tracking pixels [U]). | RECOMMENDED-DEFAULT |

### K. Legacy cutover

| ID | Rule | Status |
|---|---|---|
| BR-78 | **Legacy links.** Old checkout permalinks carrying `_campaign_key` keep working until there have been zero legacy-key orders for 30 consecutive days and every Klaviyo email that contains such a permalink is older than the TTL; never by calendar date. A legacy-key line is explicit-click evidence (BR-17). The admin shows a warning if a campaign has both link modes. | RECOMMENDED-DEFAULT |
| BR-79 | **Deliveries already in flight.** Existing pending, sent and failed rows keep their identity (line-level) and outcomes. Nothing already scheduled is re-sent, merged or re-timed; sent rows are immutable; failed rows stay failed until an admin reactivates them. Two lines of one product that are already two scheduled deliveries stay two. Existing rows are labelled campaign-specific with an explicit-click basis. New orders follow this contract. | RECOMMENDED-DEFAULT |
| BR-80 | **Order of go-live.** The new classification and delivery path goes live before the first PDP-link campaign is sent, so a customer on an old permalink who also buys a second VIP product (dropped today) is delivered both. | RECOMMENDED-DEFAULT |
| BR-81 | **Rollback.** Rolling back never strands held units: before the new path is disabled the held queue is drained, or each held unit is converted to a state the old engine handles with an explicit body chosen by an admin. Rows in new states are never left to an engine that cannot see them. | RECOMMENDED-DEFAULT |
| BR-82 | **Shadow period and exit criteria.** The new path runs in shadow beside the old handler. The difference (lines the old handler ignored that the new path would deliver) is reviewed by Scott before delivery is switched on. Exit criteria: difference reviewed, launch gate (BR-51) met, test allowlist (BR-25) off, classification decision (BR-76) made. | RECOMMENDED-DEFAULT |

### L. Reporting

| ID | Rule | Status |
|---|---|---|
| BR-83 | **Campaign-attributed revenue.** For a campaign: the net revenue (after discounts and refunds) of VIP campaign-flow lines on paid orders whose evidence includes a valid click (BR-04, BR-06) made before the order. The headline is the `explicit_click` plus `linked_click` buckets. `ambient` (the customer clicked another product of the campaign) and `ambient_order` (the clicked product is not on the order) are reported separately and never added to the headline. An order counts once per campaign. Inferred evidence (BR-15) is excluded until confirmed. | RECOMMENDED-DEFAULT |
| BR-84 | **Attribution is independent of the template.** A unit's attribution bucket does not depend on which template was sent: explicit evidence with the product default sent (campaign body missing) still counts as `explicit_click`. A campaign body is never sent without evidence (BR-14), so that combination cannot occur. | DECIDED |
| BR-85 | **Overlapping ledgers.** Campaign revenue (per campaign, paid orders), funnel revenue (`funnel_orders`, recorded at order creation, so it includes unpaid and test orders) and Klaviyo attribution (last touch, 5-day window [V-help]) are three different measures. They are labelled and never summed or reconciled. Optional mirror events to Klaviyo can be written, but Klaviyo's `GET /api/events` does not accept custom metrics in the `metric_id` filter [V], so they cannot be read back that way; reporting reads our own tables or Klaviyo's aggregate and reporting APIs. | RECOMMENDED-DEFAULT |
| BR-86 | **Currency and dates.** Reporting stores shop currency and presentment currency; the reporting currency is the shop currency (GBP presumed [U]). Revenue is not summed across currencies. Report dates use Europe/London. | RECOMMENDED-DEFAULT |
| BR-87 | **Baselines and monitoring.** Reports show the unattributed rate, share by tier, template-source mix (campaign-specific, default, held), held count and oldest age, and emails per customer per hour. An alarm compares click records with Klaviyo sends to detect theme drift (an app embed is inactive after a theme switch [V]). The business accepts that campaign numbers undercount (BR-11). | RECOMMENDED-DEFAULT |

### M. Administration, audit and notifications

| ID | Rule | Status |
|---|---|---|
| BR-88 | **Roles.** Content owner: writes and approves product-default and campaign bodies. Campaign admin: creates links, activates, pauses and completes campaigns. Admin: acknowledges confirmation prompts, changes bundle mode, holds, releases, resends, cancels and repairs deliveries, edits exclusion lists and retention settings. A technical owner: webhook security and configuration. Author and approver of a body are different people unless the client allows otherwise. Every acknowledgement records user, time and the typed text. | RECOMMENDED-DEFAULT |
| BR-89 | **Audit trail.** An append-only history records who changed what and when for links, status, bodies (with revisions), confirmation acknowledgements, holds and releases, manual sends, resends, cancels, mode changes, `rederive` and queue acknowledgements. | RECOMMENDED-DEFAULT |
| BR-90 | **Notifications.** One aggregated message per order for any number of failed or held units (today one admin email per failed line). Recipients are an explicit list per queue; today the health check goes to `email_reading.admin_notify_email` and campaign failures to `campaign_email.admin_notify_email` (audit 3). Never one alert per line. | RECOMMENDED-DEFAULT |
| BR-91 | **Webhook authenticity.** Signature verification is mandatory for the campaign webhooks (off by default today, `config/campaign_email.php:166`), enabled in stages after the secret is confirmed. | RECOMMENDED-DEFAULT |

### N. Data retention and personal data

| ID | Rule | Status |
|---|---|---|
| BR-92 | **Retention (starting points, [I]).** Raw webhook payloads (full personal data, kept forever today, no prune job exists) are reduced to the fields the system needs after 90 days. Delivery rows keep buyer email and name for 24 months for support and disputes, then are anonymised; the sent-body snapshot follows the delivery row. Click-ledger hashed IP and user agent: 30 days. Click rows not tied to any order: 90 days. The numbers need client and legal sign-off. | RECOMMENDED-DEFAULT |
| BR-93 | **Erasure requests.** A customer or shop erasure request must reach delivery rows, stored webhook payloads, order attribution evidence and sent snapshots. No handler for Shopify's privacy webhooks (`customers/redact`, `customers/data_request`, `shop/redact`) was found in `app/` or `routes/` on 2026-12-04; whether this app type must implement them, or does so elsewhere, is untested [U]. | RECOMMENDED-DEFAULT |
| BR-94 | **Customer data access level.** Buyer email in order payloads requires the app's protected-customer-data level that includes email; without it the field is redacted [V-help, search summary]. The approved level is confirmed in the Dev Dashboard before any new tier that depends on the buyer email (T4) is relied on. | RECOMMENDED-DEFAULT |

Rule count: **94** rules (BR-01 to BR-94). DECIDED 19, RECOMMENDED-DEFAULT 72, BLOCKING-OPEN 3.

---

## V5-2. Decision register

### V5-2.1 Register

Every rule in V5-1 appears here once. For DECIDED rules the last column says where it was decided. For RECOMMENDED-DEFAULT rules it says what changes if the client chooses otherwise. For BLOCKING-OPEN rules it says what is blocked. "Who confirms" names the person whose answer is needed.

Totals: **94 rules: 19 DECIDED, 72 RECOMMENDED-DEFAULT, 3 BLOCKING-OPEN.**

| ID | Rule | Status | Who confirms | Basis, or what changes if the client chooses otherwise, or what is blocked |
|---|---|---|---|---|
| BR-01 | Link form | DECIDED | Owner | Decided: Klaviyo links land on the PDP (R1). Token form is a technical consequence. |
| BR-02 | Click record (the ledger) | RECOMMENDED-DEFAULT | Tech | Without a ledger the TTL cannot be enforced and clicks cannot be audited; evidence falls back to cart attribute and line property only. |
| BR-03 | Carrier format and TTL enforceability | RECOMMENDED-DEFAULT | Tech | Keeping one token per product brings back stale stamps (cart cookie 91 days [V], `/cart/clear.js` keeps attributes [V]) and lost earlier clicks. |
| BR-04 | TTL | RECOMMENDED-DEFAULT | Owner | Shorter (7 days): less false credit, more unattributed. Longer (30 days): credits older clicks that storage rarely preserves. Only the body choice and the report change, never delivery (Q8). |
| BR-05 | Click policy (first versus last) | RECOMMENDED-DEFAULT | Owner | First-click or a campaign priority order would let an older body win and needs its own tie rule; reporting buckets change (Q8). |
| BR-06 | Campaign state at click time (stale, paused, ended, revoked, deleted) | RECOMMENDED-DEFAULT | Owner | If a pause should also void clicks already made, evidence shrinks at the moment of the pause; that needs an explicit per-campaign `ends_at` instead (Q16). |
| BR-07 | Bots, scanners and forwarded links | RECOMMENDED-DEFAULT | Tech | Accepting scanner-like clicks as evidence inflates credit; treating every click as recipient-verified overstates the numbers. |
| BR-08 | Purchase without a token | DECIDED | Owner | Decided: Q4 answered yes in rev 2. |
| BR-09 | Consent for browser-side storage | RECOMMENDED-DEFAULT | Owner and legal | If legal says storage is allowed without consent, capture runs for everyone and the unattributed rate falls. If stricter (no server-side click record either), the ledger loses clicks from declined sessions. |
| BR-10 | Accelerated checkout (Shop Pay, Apple Pay, Google Pay, Buy it now) | RECOMMENDED-DEFAULT | Owner | Hiding the buttons on attributed sessions raises the attributed share and lowers checkout conversion; it can be enabled per campaign later (Q12). |
| BR-11 | Expected loss modes and the undercount | RECOMMENDED-DEFAULT | Owner | If an undercount is not acceptable there is no other carrier available; the only lever is to report only explicit-click numbers and label them as a floor. |
| BR-12 | What the storefront may claim | RECOMMENDED-DEFAULT | Tech | Technical rule; no client alternative. |
| BR-13 | Evidence tiers | RECOMMENDED-DEFAULT | Tech | Dropping T2L, T4 or T4J removes recovery from storage loss and cross-device; the unattributed rate rises. |
| BR-14 | Conflict resolution and per-unit selection | DECIDED | Owner | Decided in the rev 2 design review: the campaign link only selects the variant. |
| BR-15 | Inferred evidence | RECOMMENDED-DEFAULT | Owner | Letting inferred evidence count fully raises variant accuracy but risks the wrong campaign body and an inflated report. |
| BR-16 | Freezing and late evidence | DECIDED | Owner | Decided in rev 2: evidence is an order fact, frozen. |
| BR-17 | Legacy key evidence | DECIDED | Owner | Decided: existing production behaviour must not regress (R5). |
| BR-18 | Delivery never depends on attribution | DECIDED | Owner | Decided in rev 2 (R-ATTR). |
| BR-19 | Paid orders only; missed webhooks | RECOMMENDED-DEFAULT | Owner | If manual or COD payment is enabled, the client names the event that counts as paid; creating units on order creation would deliver readings for unpaid orders. |
| BR-20 | Live order check before every send | RECOMMENDED-DEFAULT | Owner | Without the live check a refunded, held or disputed order can still receive the reading (today's behaviour); the client accepts that risk or accepts extra Shopify reads and a small delay. |
| BR-21 | Outcomes of the live check | RECOMMENDED-DEFAULT | Owner | If Scott prefers to always deliver on a dispute, disputes do not hold; fraud and merchant holds should still hold. |
| BR-22 | Order sources: test, draft, POS, staff, exchange | RECOMMENDED-DEFAULT | Owner | If comp orders should email, leave the exclusion list empty; if test orders should deliver, put the address on the allowlist. |
| BR-23 | B2B and wholesale | RECOMMENDED-DEFAULT | Owner | Client confirms that no wholesale buyer purchases readings. |
| BR-24 | Missing recipient email | RECOMMENDED-DEFAULT | Tech | Technical rule; no client alternative. |
| BR-25 | Test allowlist in production | RECOMMENDED-DEFAULT | Tech | Technical rule; no client alternative. |
| BR-26 | Fulfilment honesty | RECOMMENDED-DEFAULT | Tech | Technical rule; no client alternative. |
| BR-27 | Classes | DECIDED | Owner | Decided: rev 3 scoping rule. |
| BR-28 | Ambiguous product | RECOMMENDED-DEFAULT | Owner | Alternative is to leave ambiguous orders failed as today; they then page per line and need manual repair. |
| BR-29 | Registry scope and freshness | RECOMMENDED-DEFAULT | Owner | Required in effect for any ACTIVE VIP product; if VIP products are only ever unlisted, widening is harmless. A narrower registry reintroduces silent non-delivery (Q18). |
| BR-30 | Removing the vip tag | RECOMMENDED-DEFAULT | Owner | If Scott wants un-tagging to be the way to pause a reading, the finding is suppressed for that action and new orders deliberately get no email. |
| BR-31 | Reclassification after an order | DECIDED | Owner | Decided: rev 3 snapshot rule. |
| BR-32 | One body per product | RECOMMENDED-DEFAULT | Content owner | Per-variant bodies would change the data model and the editor. |
| BR-33 | Subscriptions and selling plans | RECOMMENDED-DEFAULT | Owner | If subscription readings exist, the client defines one email per renewal or once only. |
| BR-34 | Free and zero-price lines | RECOMMENDED-DEFAULT | Owner | If free readings should not be delivered, a free-item exclusion is added. |
| BR-35 | Product changed after the order | DECIDED | Owner | Decided: changes at any time never leave an order undelivered (R8). |
| BR-36 | Identity: one unit per product per order | DECIDED | Owner | Decided: one email per VIP product purchased (rev 2). The same-product-twice consequence is BR-38. |
| BR-37 | Quantity | RECOMMENDED-DEFAULT | Owner | One email per unit of quantity is a switch; it raises the email count and leaves the gift-recipient problem unsolved (Q15; replaces the rev 1-4 default "one per line"). |
| BR-38 | Same product more than once in one order | RECOMMENDED-DEFAULT | Owner | Two emails for two lines is a switch; the customer receives identical emails (Q23). |
| BR-39 | Repeat purchase across orders | RECOMMENDED-DEFAULT | Owner | Holding the second purchase for review adds queue load and delays a paid customer. |
| BR-40 | Number of products | DECIDED | Owner | Decided: N products, any number (R11). |
| BR-41 | Native bundles: components by default, parent by opt-in | DECIDED | Owner | Decided: default components (owner's one-per-product rule). The parent opt-in exception is a recommended default of off; enabling it per bundle needs the owner (Q10). |
| BR-42 | Fulfilment per unit | RECOMMENDED-DEFAULT | Warehouse | Fulfilling the whole order needs warehouse agreement; otherwise orders stay partially fulfilled. |
| BR-43 | Template chain | DECIDED | Owner | Decided: campaign, then product default, then held. |
| BR-44 | What counts as a usable body | RECOMMENDED-DEFAULT | Content owner | A lower or no threshold lets near-empty bodies be sent to paying customers. |
| BR-45 | When the chain runs, and what is kept | RECOMMENDED-DEFAULT | Owner | If customers must get the body as at purchase, the body is stored at purchase and unsent buyers can no longer be fixed by editing. |
| BR-46 | Frame and footer source | RECOMMENDED-DEFAULT | Tech | Technical rule; the content question is BR-76. |
| BR-47 | No per-campaign hold policy in v1 | RECOMMENDED-DEFAULT | Owner | If Scott wants a never-fall-back campaign now, its units are held and the SLA in BR-49 applies to them. |
| BR-48 | What held means | DECIDED | Owner | Decided: held, not failed; auto-release (R9). The reason list is a recommended refinement. |
| BR-49 | Hold SLA and escalation | RECOMMENDED-DEFAULT | Owner | A shorter SLA raises queue pressure; an automatic customer message needs approved wording and is a message sent on the business's behalf. |
| BR-50 | Owner of the held and findings queues | BLOCKING-OPEN | Owner | Blocks go-live. Options: a named person on the client side, or a managed service arrangement. |
| BR-51 | Launch gate: default bodies | BLOCKING-OPEN | Owner and content owner | Blocks go-live (Q19: who writes them, in whose voice, by when; AI draft plus review is the proposed route). Without it the held queue is the normal path. |
| BR-52 | Base schedule and sending window | RECOMMENDED-DEFAULT | Owner | No window keeps today's 24x7 sends (including 03:00); a different timezone rule needs customer location data that does not exist. |
| BR-53 | Same-day upgrade with several units | RECOMMENDED-DEFAULT | Tech | Technical rule; no client alternative. |
| BR-54 | Order and spacing of N emails | RECOMMENDED-DEFAULT | Owner | A different order or a zero gap is a setting (Q21); a zero gap sends all N emails in one minute as today. |
| BR-55 | Per-customer minimum gap | RECOMMENDED-DEFAULT | Owner | A longer gap smooths volume but lengthens waits; no gap allows bursts. |
| BR-56 | Email volume per customer | RECOMMENDED-DEFAULT | Owner | A digest email at a threshold changes the product (the owner rule is one per product) and needs a composed template. |
| BR-57 | Sending capacity | RECOMMENDED-DEFAULT | Client IT | If the limit is below peak volume the stagger widens or a different sending service is needed. |
| BR-58 | Cancelled order | DECIDED | Owner | Decided: existing behaviour is kept (R5); sent stays sent. |
| BR-59 | Refund per unit | RECOMMENDED-DEFAULT | Owner | Cancelling on any refund would withdraw readings customers still paid for. |
| BR-60 | Refund or cancel before paid | RECOMMENDED-DEFAULT | Tech | Technical rule; no client alternative. |
| BR-61 | Refund or cancellation after the email is sent | RECOMMENDED-DEFAULT | Owner | Unsending is impossible once sent; the policy only changes wording and reporting. |
| BR-62 | Returns and exchanges | RECOMMENDED-DEFAULT | Owner | Client confirms that readings are not exchanged. |
| BR-63 | Order edits | RECOMMENDED-DEFAULT | Tech | Technical rule; no client alternative. |
| BR-64 | Several refunds on one order | RECOMMENDED-DEFAULT | Tech | Technical rule; no client alternative. |
| BR-65 | Unlinking with pending units | DECIDED | Owner | Decided: no late change may strand a paid order (R8) and held is not failed (R9). |
| BR-66 | No invisible unit | RECOMMENDED-DEFAULT | Tech | Technical rule; the alternative is silent stranding. |
| BR-67 | Pause | RECOMMENDED-DEFAULT | Owner | If pause should also stop sends, units move to held at pause time and the queue owner must handle them. |
| BR-68 | End, complete, archive, delete | RECOMMENDED-DEFAULT | Owner | Re-checking campaign status at send time would let completing a campaign silently stop paid deliveries. |
| BR-69 | Status versus dates | RECOMMENDED-DEFAULT | Owner | Dates could instead control status automatically; that adds surprise. |
| BR-70 | Funnels, bundles and links changed after a campaign is live | DECIDED | Owner | Decided: a bundle or funnel never decides whether an email is sent (R6); late changes never strand orders (R8). |
| BR-71 | Funnel-side limits (ADR 0031) | DECIDED | Owner | Decided: ADR 0031 accepted 2026-12-03. |
| BR-72 | Funnels that cannot be evaluated | RECOMMENDED-DEFAULT | Tech | Technical rule; no client alternative. |
| BR-73 | Coverage vocabulary and wording | RECOMMENDED-DEFAULT | Owner | Treating default-only as a problem would raise noise on every funnel; treating it as fine hides intent. |
| BR-74 | Recipient | RECOMMENDED-DEFAULT | Owner | A recipient field needs a checkout or cart capture and changes the data model. |
| BR-75 | Bounce and invalid email | RECOMMENDED-DEFAULT | Owner and client IT | If bounces cannot be received the rule becomes manual: support learns of bounces from the customer. |
| BR-76 | Email classification: service versus marketing | BLOCKING-OPEN | Owner and legal | Blocks the email frame and any consent or suppression design. Recommended default: strip the promotion (Option A), optionally add a separate marketing email later (Option C). |
| BR-77 | Open-tracking pixel | RECOMMENDED-DEFAULT | Owner and legal | Keeping the pixel makes open data available but may need consent or an unsubscribe route. |
| BR-78 | Legacy links | RECOMMENDED-DEFAULT | Owner | A fixed cutoff date risks orders from old emails losing their body choice (Q9). |
| BR-79 | Deliveries already in flight | RECOMMENDED-DEFAULT | Owner | Merging in-flight duplicates would change what customers were already scheduled to receive. |
| BR-80 | Order of go-live | RECOMMENDED-DEFAULT | Owner | The other order leaves a window where old links work but the second product is silently not delivered. |
| BR-81 | Rollback | RECOMMENDED-DEFAULT | Owner | Without this rule a rollback leaves paid customers invisible to the old engine. |
| BR-82 | Shadow period and exit criteria | RECOMMENDED-DEFAULT | Owner | Skipping shadow means the first sign of newly delivered products is a customer's inbox. |
| BR-83 | Campaign-attributed revenue | RECOMMENDED-DEFAULT | Owner | If the number drives commission or ROI decisions, the client states which buckets count; adding ambient credits unclicked products. |
| BR-84 | Attribution is independent of the template | DECIDED | Owner | Decided in rev 2: attribution is order-level evidence; the template is a separate question. |
| BR-85 | Overlapping ledgers | RECOMMENDED-DEFAULT | Owner | Summing them double-counts orders that carry both a campaign and a funnel. |
| BR-86 | Currency and dates | RECOMMENDED-DEFAULT | Owner | A different reporting currency needs a stated conversion rule. |
| BR-87 | Baselines and monitoring | RECOMMENDED-DEFAULT | Owner | Without a baseline nobody can tell a healthy undercount from broken capture. |
| BR-88 | Roles | RECOMMENDED-DEFAULT | Owner | A single-role setup is simpler but removes the second pair of eyes on content sent to paying customers. |
| BR-89 | Audit trail | RECOMMENDED-DEFAULT | Tech | Technical rule; no client alternative. |
| BR-90 | Notifications | RECOMMENDED-DEFAULT | Owner | Per-line alerts cause an alert storm at N above 2. |
| BR-91 | Webhook authenticity | RECOMMENDED-DEFAULT | Tech | Technical rule; leaving it off lets anyone inject orders. |
| BR-92 | Retention (starting points, [I]) | RECOMMENDED-DEFAULT | Owner and legal | Longer retention increases exposure; shorter retention weakens dispute evidence. |
| BR-93 | Erasure requests | RECOMMENDED-DEFAULT | Owner and legal | If erasure is not handled, personal data outlives the customer's request. |
| BR-94 | Customer data access level | RECOMMENDED-DEFAULT | Tech | Technical rule; without the level the email-based tier cannot work. |

### V5-2.2 Email classification: service message or direct marketing (BR-76, BLOCKING-OPEN)

Research on public guidance and on this repository, not legal advice. Scott and a legal adviser decide.

**Facts from the code (verified 2026-12-04).** The built-in delivery footer is promotional: a premium text-reply service ("text SCOTT to 85358", 18+, GBP 1 per message), "special offers" via Instagram, and a charity message (`app/Mail/CampaignEmailMail.php:75-98`). The template notes that SMS-upsell copy is baked into the header image itself (`resources/views/mail/campaign-email.blade.php:37`). Header, intro and footer are editable per campaign product, so any campaign can add more promotion. There is no unsubscribe link, no `List-Unsubscribe` header, no suppression list and no consent check anywhere in the delivery path (grep for unsubscribe in the mail and view code found nothing). A tracking pixel is added to tracked sends. One order can send N such emails. The report asked "is it marketing?" in rev 3 (Q6, Q7); the code already answers yes for the default frame.

**Facts from the ICO (primary source, read directly in audit 2) [V].** Service messages are non-promotional administrative messages. If a service message includes promotional elements it is direct marketing even when promotion is not its main purpose (the ICO's own example is a payment-failure notice that also promotes). General branding or logos alone do not make a message marketing. A neutral tone is not decisive: the test is why the sender is contacting the person and whether the content promotes the sender's products or services. If a message is direct marketing, the electronic mail rules require consent, or the soft opt-in: details obtained directly in a sale, marketing only the sender's own similar products or services, a simple opt-out offered when the details were first collected and in every later message [V-help, search summary; the ICO page was not opened]. An ICO notice of January 2026 fined GBP 225,000 where the soft opt-in failed because no opt-out was offered at collection [V-help, search summary].

**Judgement [I], not an ICO statement about this case.** The reading is the product the customer paid for, so its content is service content. A footer that promotes a paid text-reply service and special offers is promotion, so it likely makes the whole email direct marketing. Social links alone are closer to branding, but the ICO decides on content and context, not format.

**Options**

| Option | What it means | Advantages | Disadvantages and risks |
|---|---|---|---|
| A. Strip the promotion from the delivery email | The email is a pure service message: reading, a neutral footer (brand name, why they received it, contact route), no SMS upsell, no offers, no promotional header image. No unsubscribe needed for it. | Lowest legal exposure. Delivery stays independent of marketing consent, which the owner's rules require (R4, R9). No consent or suppression logic in the delivery path. N emails carry no marketing multiplier. Simplest. | Loses the upsell revenue path in this email. Footer and header image must be rewritten (the image has SMS copy baked in). |
| B. Keep the promotion, treat the email as marketing | Consent or soft opt-in for every recipient; unsubscribe link and header in every email; a suppression list checked before each send; sync with Klaviyo consent state; a marketing opt-out at checkout to rely on soft opt-in. | Keeps the upsell in the paid email. | A customer who paid but is unsubscribed, or never consented, cannot lawfully receive the marketing-bearing email: either the paid product is not delivered (breaks R4 and R9) or a different email is sent (which is Option C). N emails each need the unsubscribe route. Highest build and legal risk. |
| C. Split: a clean delivery email plus a separate marketing email | Delivery is Option A. A separate marketing email, to consented or soft-opt-in profiles only, carries the upsell with unsubscribe and suppression (it can come from Klaviyo, which already holds consent and unsubscribe state [I]). | Keeps an upsell route and keeps delivery independent. Marketing is lawful and can be measured. | Up to twice the emails unless one marketing email per order is used. Needs a consent or soft-opt-in position that depends on the checkout (unknown, [U]). Extra send path and timing rules. |

**Recommendation.** Adopt **Option A as the launch default (BR-76)** and treat **Option C as a separate, later decision** once A is live and the number of consenting customers is known. **Reject Option B.** Reasoning: only A (and the delivery half of C) keeps the paid delivery independent of marketing consent. B couples delivery to consent and unsubscribe status, which contradicts the owner's rules that a missing condition never leaves a paid VIP product undelivered and that held is not failed. C restores a marketing route safely and can be added without touching delivery.

**What changes under each choice.** A: footer and header image rewritten; open-tracking pixel off pending legal (BR-77); no suppression or unsubscribe logic. B: add a suppressed state with a fallback for paid-but-suppressed customers, unsubscribe link and header on every email, checkout opt-out, suppression sync, pixel consent. C: A plus a second send path, a volume rule for marketing emails, and consent capture.

**Questions for legal.** (1) Do the SMS upsell, the Instagram "special offers" line and the charity message each count as promotion? (2) Is the proposed neutral footer wording acceptable? (3) Does the open-tracking pixel need consent in a service email? (4) Does soft opt-in apply to Scott's customers: does the Shopify checkout present a marketing opt-out at the point of sale (unknown, [U])? (5) Is the click token stored in the browser covered by the same consent position (BR-09)?

**What this blocks.** The email frame and footer, the header image replacement, the pixel decision and any consent or suppression design. It does not block the other delivery rules.

### V5-2.3 BLOCKING-OPEN list

- **BR-50 Owner of the held and findings queues** (confirms: Owner). Blocks go-live. Options: a named person on the client side, or a managed service arrangement.
- **BR-51 Launch gate: default bodies** (confirms: Owner and content owner). Blocks go-live (Q19: who writes them, in whose voice, by when; AI draft plus review is the proposed route). Without it the held queue is the normal path.
- **BR-76 Email classification: service versus marketing** (confirms: Owner and legal). Blocks the email frame and any consent or suppression design. Recommended default: strip the promotion (Option A), optionally add a separate marketing email later (Option C).

---

## V5-3. Fix-contradictions pass

### V5-3.1 The 16 contradictions and their resolution

All 16 contradictions found by the scenario audit are resolved. Where a section kept stale text it was edited in place or carries a `[v5: ...]` pointer.

| # | Contradiction | Resolution (rule) | Where corrected |
|---|---|---|---|
| 1 | Unit key `line:{id}` or `group:{id}` in 5.2.1, 5.2.3, 6.3, 7.1 versus `product:{product_id}` in 5.9.6 | One unit per product per order (BR-36) | 5.2.1, 5.2.3 idempotency sentence, 6.3 flowchart, 7.1 `unit_key` rows |
| 2 | Q15 default "one per line" versus "one email per unit" in 5.2.3 and R-ONE-EMAIL; Q23 open while 5.9.6 treats it as decided | Quantity does not multiply (BR-37); same product twice is one unit (BR-38); both still need a client yes | Q15, Q23, 5.2.3 |
| 3 | R-NO-JOIN (delivery never reads funnels) versus ordering units by funnel position and reading `_zb_idx` and `_zb_role` | Order by first appearance in the order's lines; `_zb_*` are analytics only (BR-54) | 5.9.9, 5.9.13 |
| 4 | Owner decision "one email per VIP product, never per bundle" versus native-bundle default `parent` mode | Default `components`; parent only by explicit per-bundle opt-in (BR-41) | 5.2.3 table and rationale, 5.2.6 #6, 5.8 #3, Q10 |
| 5 | Owner chain campaign, default, held versus a fourth `generic_default` step and per-campaign `fallback_policy = hold` | Three steps; generic step and fallback policy removed (BR-43, BR-47) | 1.2 #5, 5.2.4, 5.8 #2, 6.3, 7.1, 9.2, Q19 |
| 6 | 14-day TTL versus a cart attribute `{product_id: token}` with no timestamp | Entries carry `{token, timestamp}`; ledger confirms (BR-03, BR-04) | 5.1 capture protocol and notes, 5.9.13 |
| 7 | "Both kept in evidence" versus one token per product; ledger not a tier; `cart_token` with no consumer | Ledger join is tier T2L; evidence is a merged list (BR-13, BR-14) | 5.1 tier table, 7.1, 7.6 |
| 8 | Registry blind spots called the top risk, but only absent ids get a live lookup and B3 was optional | Registry covers any status; stale rows rechecked (BR-29) | 1.3 #2, 5.2.2, 5.7 B3, Q1, Q18 |
| 9 | Q1 closed and "held not failed" versus ambiguous products left `failed` with one alert per line | One held work item and one alert per order (BR-28) | 5.2.2, 5.2.9 #14, 5.6.3 #2 |
| 10 | Rev 3 dropped the funnel trigger from the VIP-lost finding versus the 5.8 #1 risk | Finding when linked, open units, recent paid order or live funnel (BR-30) | 5.6.2 viii, 5.6.3 #15 |
| 11 | Effort totals (16-19, 17.5-21, phase rows) not reconciled | Phase rows are rev 3 values; the 9.3 delta and v5 are not folded in and not re-estimated (note added) | 9 |
| 12 | Numbering (9.3 before 9.2), fused row in 2.8, "5.8 pointer row" | Renumbered, row split, pointer corrected | 9.2/9.3, 2.8, this changelog |
| 13 | Evergreen frame seeded from `UnlistedProduct` while campaign saves write back to it: frame in three places | One frame per email from the sent row; `UnlistedProduct` is prefill only (BR-46) | 5.2.4 Option A |
| 14 | Stagger offsets versus same-day upgrade: `expediteOrder` writes one time on all unclaimed units | Recompute the stagger from the new base (BR-53) | 5.9.9 |
| 15 | Funnel CONTEXT "a product is at most one Offer Product per funnel" (ADR 0031, dropdown) versus 2.8 "same product twice via two variants" | 2.8 rewritten for ADR 0031; delivery is one unit per product in both modes (BR-71) | 2.8, 2.5 |
| 16 | Fulfilment of covered lines (5.2.8) versus all member lines (5.9.8) | Fulfil all member lines of the unit; parent mode fulfils covered VIP lines only (BR-42) | 5.2.8, 7.1 |

### V5-3.2 Code and behaviour corrections (verified against HEAD f3dbb15)

| Earlier statement | Reality | Rule |
|---|---|---|
| Unlinking: "the send job then fails them" (changelog rev 2, 2.7 #15) | Pending rows with a null pairing are never claimed, never fail, never alert (`CampaignDeliveryLifecycle.php:50`, `:487`) | BR-65, BR-66 |
| Cancel and refund "throw to retry if paid not processed" (2.4) | Only `orders/cancelled` throws; a refund before paid is lost (`CampaignOrderCancelledHandler.php:53-55`) | BR-60 |
| "Cancel cancels unsent deliveries" | Only `pending` and `generated`; quantity ignored on refund (`:98-109`) | BR-58, BR-59 |
| Funnel: 1-20 items, total quantity at least 2, same product via two variants (2.8, changelog rev 4) | At least 2 distinct products, at most 20 products and 100 variants, Function config at most 10,000 bytes; `separate` is the default (ADR 0031) | BR-71 |
| A VIP product with no campaign row "is ignored or failed" (1.1 #6) | Whole event `ignored('no_matching_product')` when no line has a row; otherwise unlinked lines are skipped with no record (`CampaignOrderPaidHandler.php:79-81`, `:136-138`) | BR-24, BR-29, BR-66 |
| A vip-tagged Reading product "is simply Reading flow" (5.2.2) | The Reading handler refuses it; if also linked, both flows create failed rows and page (`ReadingOrderPaidHandler.php:129-152`) | BR-27, BR-28 |
| Alerts go to the campaign admin (2.4, 5.6) | The health check goes to `email_reading.admin_notify_email` | BR-90 |
| Delivery email body personalised or per customer | Body is static HTML; no greeting or quantity placeholder | BR-37 |
| Sends are timed (1.1 #2) | Uniform random 3-7 days, any hour, order-wide `scheduled_at` shared by all lines | BR-52, BR-54 |
| The test allowlist is a harmless filter | If set in production it silently ignores every non-listed order | BR-25 |
| Webhook payload kept as a log | Full payload with personal data kept forever, no prune job | BR-92 |

### V5-3.3 Three new platform limits and the evidence design

| Limit (primary source, audit 2) | Effect on the design |
|---|---|
| Klaviyo `GET /api/events` rejects custom metrics in the `metric_id` filter [V] | Optional mirror events (5.4) can be written but not read back through that endpoint. Reconciliation and reporting use our own tables or Klaviyo aggregate and reporting APIs (BR-85). The Clicked Email read (tier T4) is unaffected: it is a built-in metric, but its fields are still [U] (experiment E-4). |
| A Shopify Function does not receive metafield values over 10,000 bytes [V] | The funnel config is bound by 10,000 bytes, which ADR 0031 already enforces on save and on sync. The earlier 128 KB figure is only storage. The practical product count per funnel is whatever fits (BR-71, experiment E-6). |
| `__` cart attributes cannot be read through `/cart.js` or Liquid [V] | The embed cannot verify its own stamp from the cart. The only verification is the order itself or the ledger's acceptance of the beacon. Nothing may display "attributed" before an order proves it (BR-12). Whether a `__` attribute can be written at all is [U] (experiment E-3). |

**The click ledger as the evidence source.** After these limits the ledger is the only component that can answer "was there a valid click, when, for which product and campaign". The cart attribute and the line property are pointers into it. They carry `{token, timestamp}` so the TTL can be enforced (BR-03), and the join by cart token or visitor id (tier T2L, BR-13) recovers evidence when the cart attribute is lost. What the embed can verify: that the beacon was accepted. What it cannot verify: that the cart, checkout or order carried the stamp. Other limits confirmed by audit 2 and relied on here: accelerated checkout drops cart attributes [V-help]; cross-topic webhook order is not guaranteed [V]; the journey summary can be not ready at webhook time [V]; buyer email in webhooks needs the protected-data level that includes email [V-help].

---

## V5-4. Scenario coverage matrix (final)

### V5-4.1 Matrix

Every scenario family from the red-team audit (ids are the audit's section.number). Status: **COVERED** = handled by sections 1-10 unchanged or by existing behaviour; **COVERED-BY-V5-RULE** = closed by the rule shown; **BLOCKING-OPEN** = cannot be closed until the client answers. A note "E-n" or "C-n" means the rule's behaviour or evidence depends on an experiment or confirmation in V5-4.2.

Totals: 80 rows: COVERED 12, COVERED-BY-V5-RULE 66, BLOCKING-OPEN 2.

| Audit ids | Scenario family | Final status | Rule | Note |
|---|---|---|---|---|
| 1.1 | Two campaigns clicked for the same product | COVERED-BY-V5-RULE | BR-03, BR-05, BR-13 |  |
| 1.2, 2.6 | Stale token or stale cart attribute | COVERED-BY-V5-RULE | BR-03, BR-04 |  |
| 1.3 | Forwarded or publicly posted link | COVERED-BY-V5-RULE | BR-07, BR-83 |  |
| 1.4 | No JavaScript, blocked storage, ad blockers | COVERED-BY-V5-RULE | BR-09, BR-11, BR-87 |  |
| 1.5 | In-app browsers | COVERED-BY-V5-RULE | BR-11 | Expected unattributed; see confirmation C-2 |
| 1.6, 1.7 | Safari tracking prevention, private mode, cleared storage | COVERED-BY-V5-RULE | BR-04, BR-11 |  |
| 1.8 | Cross-device | COVERED-BY-V5-RULE | BR-11, BR-13, BR-15 | Attribution upside depends on E-4; fallback is default template |
| 1.9 | Direct PDP, no token | COVERED | BR-08 | Q4 answered rev 2 |
| 1.10 | Token for deleted, paused or expired campaign | COVERED-BY-V5-RULE | BR-06, BR-67, BR-69 |  |
| 1.11 | Klaviyo redirect strips or duplicates `vc` | COVERED-BY-V5-RULE | BR-01 | Primary carrier depends on E-1 (can change the design) |
| 1.12 | Link scanners and mail-privacy pre-fetch | COVERED-BY-V5-RULE | BR-07, BR-15 | Scanner behaviour in E-1 |
| 1.13 | Variant URL or different PDP | COVERED-BY-V5-RULE | BR-14, BR-83 |  |
| 2.1 | N items in one funnel add | COVERED-BY-V5-RULE | BR-36, BR-40, BR-71 | Widget and Function at N: E-6 |
| 2.2, 2.5 | Same product twice, or in two funnels | COVERED-BY-V5-RULE | BR-38 | Discount outcome in E-6; still needs client yes (Q23) |
| 2.3 | Quantity above 1 | COVERED-BY-V5-RULE | BR-37, BR-74 | Client yes (Q15) |
| 2.4 | VIP product not the clicked one | COVERED-BY-V5-RULE | BR-14, BR-83 |  |
| 2.7 | Cart attribute overwritten by a later click | COVERED-BY-V5-RULE | BR-03, BR-05 |  |
| 2.8 | Discount-code links | COVERED-BY-V5-RULE | BR-01 |  |
| 2.9 | Free gifts and zero-price lines | COVERED-BY-V5-RULE | BR-34 |  |
| 2.10 | Subscriptions and selling plans | COVERED-BY-V5-RULE | BR-33 | Confirm none sold |
| 2.11 | Add-on delivery-upgrade lines | COVERED | BR-53 | Existing behaviour |
| 2.12 | Product removed from cart, funnel discount breaks | COVERED | BR-70 | Funnel concern, never delivery |
| 3.1 | Shop Pay, Apple Pay, Buy it now | COVERED-BY-V5-RULE | BR-10 | Property survival: E-3 |
| 3.2, 4.6 | Draft, POS, staff, exchange orders | COVERED-BY-V5-RULE | BR-22, BR-62 |  |
| 3.3 | B2B and wholesale | COVERED-BY-V5-RULE | BR-23 | Confirm none |
| 3.4 | Test orders | COVERED-BY-V5-RULE | BR-22, BR-25 |  |
| 3.5 | Pending payment | COVERED-BY-V5-RULE | BR-19 | Event semantics: E-5 |
| 3.6, 3.7, 4.11 | Fraud hold, dispute, lost cancel or refund webhook | COVERED-BY-V5-RULE | BR-20, BR-21 | Readability of states: E-7 |
| 3.8 | Multi-currency | COVERED-BY-V5-RULE | BR-86 |  |
| 3.9 | Guest order, missing email | COVERED-BY-V5-RULE | BR-24 |  |
| 3.10, 4.9 | Missed or delayed webhooks | COVERED-BY-V5-RULE | BR-19, BR-20 |  |
| 4.1 | Order edits | COVERED-BY-V5-RULE | BR-63 |  |
| 4.2 | Partial refund, goodwill refund | COVERED-BY-V5-RULE | BR-59, BR-64 |  |
| 4.3 | Full cancel | COVERED | BR-58 | Existing |
| 4.4 | Return or RMA | COVERED-BY-V5-RULE | BR-62 |  |
| 4.5 | Split shipments | COVERED | BR-42 |  |
| 4.7, 8.3 | Same customer buys the same reading twice | COVERED-BY-V5-RULE | BR-39 |  |
| 4.8 | Duplicate or out-of-order webhooks | COVERED | BR-60 | Existing inbox dedup plus BR-60 |
| 4.10 | Cancel after sent | COVERED-BY-V5-RULE | BR-61 |  |
| 4.12 | Cancel before paid | COVERED-BY-V5-RULE | BR-60 |  |
| 5.1 | Product retagged after order | COVERED-BY-V5-RULE | BR-30, BR-31 |  |
| 5.2, 5.4, 5.5, 5.9 | Stale registry, ACTIVE VIP product, unlisted to listed | COVERED-BY-V5-RULE | BR-29 | Confirm status of VIP products |
| 5.3, 5.10 | Product deleted, archived, renamed | COVERED | BR-35 |  |
| 5.6 | Variant-level body differences | COVERED-BY-V5-RULE | BR-32 | Confirm variants share a body |
| 5.7, 5.8 | Product moves flow, in both flows | COVERED-BY-V5-RULE | BR-27, BR-28, BR-31 |  |
| 6.1, 6.2 | Empty body, AI generation failure | COVERED-BY-V5-RULE | BR-44 |  |
| 6.2 (launch), 7.7, 10.4 | Default bodies exist before launch; alert fatigue | BLOCKING-OPEN | BR-51 | Owner, voice and date unassigned (Q19) |
| 6.3, 6.4, 10.5 | Body edited or default added after the order | COVERED-BY-V5-RULE | BR-45 |  |
| 6.5 | Campaign template deleted | COVERED-BY-V5-RULE | BR-65, BR-68 |  |
| 6.6 | Several templates per product | COVERED | BR-32 | Out of scope by design |
| 6.7 | Default stale versus campaign tone | COVERED-BY-V5-RULE | BR-47 |  |
| 6.8 | Generic body step | COVERED-BY-V5-RULE | BR-43 | Removed |
| 6.9 | Frame and footer source | COVERED-BY-V5-RULE | BR-46, BR-76 |  |
| 7.1 | Campaign paused, ended, deleted with pending units | COVERED-BY-V5-RULE | BR-65, BR-67, BR-68 |  |
| 7.2, 7.3 | Funnel created, edited, deleted, repriced after live | COVERED | BR-70, BR-71 |  |
| 7.4 | Funnel with products of two campaigns | COVERED | BR-14 |  |
| 7.5 | Definition of uncovered | COVERED-BY-V5-RULE | BR-73 | Wording sign-off |
| 7.6 | Broad, collection and tag funnels | COVERED-BY-V5-RULE | BR-72 |  |
| 7.8 | Status versus start and end dates | COVERED-BY-V5-RULE | BR-69 |  |
| 8.1 | Send timing and hours | COVERED-BY-V5-RULE | BR-52 |  |
| 8.2, 8.9 | N emails to one customer, release burst | COVERED-BY-V5-RULE | BR-53, BR-54, BR-55, BR-56 |  |
| 8.4 | Gift or recipient differs from buyer | COVERED-BY-V5-RULE | BR-74 | Confirm gifting |
| 8.5 | Invalid email, bounce | COVERED-BY-V5-RULE | BR-75 | Bounce receipt is [U] |
| 8.6, 8.12 | Consent, unsubscribe, promotional footer, tracking pixel | BLOCKING-OPEN | BR-76, BR-77 | Decision and legal read (V5-2.2) |
| 8.7 | Fulfilment of N lines | COVERED-BY-V5-RULE | BR-42, BR-26 | Warehouse confirms |
| 8.8 | Held longer than 7 days | COVERED-BY-V5-RULE | BR-48, BR-49 | Queue owner is BLOCKING-OPEN (BR-50) |
| 8.10 | Order email differs from Klaviyo profile | COVERED-BY-V5-RULE | BR-15 |  |
| 8.11 | Customer says not received | COVERED | BR-45 | Delivery Proof, send history, resend exist |
| 9.1, 9.5 | In-flight emails with old permalinks | COVERED-BY-V5-RULE | BR-78 |  |
| 9.2 | Deliveries already scheduled at deploy | COVERED-BY-V5-RULE | BR-79, BR-66 |  |
| 9.3 | Old and new handler in shadow | COVERED-BY-V5-RULE | BR-80, BR-82 |  |
| 9.4 | Rollback with new statuses present | COVERED-BY-V5-RULE | BR-81 |  |
| 10.1 | Admin permissions | COVERED-BY-V5-RULE | BR-88 | Client names people |
| 10.2 | Audit trail | COVERED-BY-V5-RULE | BR-45, BR-89 |  |
| 10.3 | Reporting definition and revenue | COVERED-BY-V5-RULE | BR-83, BR-84, BR-85 | Client confirms headline |
| 10.6 | Personal data and retention | COVERED-BY-V5-RULE | BR-92, BR-93 | Legal sign-off |
| 10.7 | Webhook signature | COVERED-BY-V5-RULE | BR-91 |  |
| 10.8 | Silent non-delivery observability | COVERED-BY-V5-RULE | BR-24, BR-66, BR-87 |  |
| 10.9 | API version drift | COVERED | section 9 risk 8 | Schedule independently |
| 10.10 | Sending capacity | COVERED-BY-V5-RULE | BR-57 | Provider limit is [U] |

### V5-4.2 Remaining [U] items, with the exact experiment

Source: the report's own [U] items plus audit 2. Nothing here was run: no dev store was available to the audits. Items closed by primary sources in audit 2 and now marked [V] in the body: Function limits (11 million instructions, 128 kB input, 40 kB output at 200 lines, metafield values over 10,000 bytes not returned), the 500-line cart cap and 30-day cart expiry, `lineExpand` 150 items, and the absence of a documented campaign-id template variable.

**Experiments that can change the design** (run before the affected rule is frozen)

| Id | Experiment (exact) | Observe | If the result is bad, what changes |
|---|---|---|---|
| E-1 | Klaviyo redirect. Send a campaign to 2 internal profiles with a button URL `https://STORE/products/HANDLE?vc=TESTTOKEN`, UTM tracking on with one static custom parameter, website tracking on. Follow the received link with `curl -sIL`. Repeat with click tracking off for the recipient, with `clicktracking=off` on the link, and with a mail-privacy pre-fetch or scanner. Also try `{{ person.first_name }}` and `{{ email_message.id }}` inside the href. | Final URL: is `vc` present, re-ordered or re-encoded; are `utm_*` and `_kx` appended correctly; what happens to a fragment; does a pre-fetch reach our ledger. | If `vc` does not survive, the primary evidence tiers fail and the link carrier must change (BR-01): re-evaluate the rejected short-link option or a discount-code carrier. If a per-recipient value renders, tokens could become per-recipient and clicks recipient-verified (BR-07). |
| E-2 | Native bundle order shape. In a dev store create (a) a Shopify-native fixed bundle of 3 VIP products and 1 non-VIP and (b) a Cart Transform expand bundle; add each with `_vc` on the parent line. Capture the raw `orders/create` and `orders/paid` bodies and GraphQL `lineItems{lineItemGroup{id title customAttributes{key value}} customAttributes{key value}}`. Query the PDP product's `requiresComponents`. Fulfil one component, refund one component, attempt an order edit that adds a unit. | Parent line present or absent; `line_item_groups` fields and `parent_line_item_id`; which lines carry `_vc`; whether the PDP product is itself a native bundle; webhook sequence for fulfil, refund, edit. | BR-41 is moot if the PDP product is a plain product; otherwise parent resolution, component fulfilment (BR-42) and refund mapping (BR-59) change. |
| E-3 | Checkout path matrix. On a PDP with the embed, stamp a normal-named attribute `vc_test`, a `__vc` attribute and a line property `_vc_line` through `/cart/update.js` (awaited before navigating). Run four checkouts: add to cart then checkout, cart drawer, Buy it now, Shop Pay and Apple Pay in test mode. Read each order through GraphQL `order{customAttributes{key value} lineItems(first:10){nodes{customAttributes{key value}}}}` and the raw webhook. Also check that the funnel "Add & Go to cart" path and the Function repo do not strip `_`-prefixed properties. | Where each of the three markers lands per path; whether `__` can be written. | Decides which carrier is primary (BR-03), whether accelerated buttons matter (BR-10) and whether `__` is usable (BR-12). |
| E-4 | Klaviyo Clicked Email raw event. After E-1 call `GET /api/events?filter=and(equals(metric_id,"CLICKED_EMAIL_ID"),equals(profile_id,"ID"))` on revision 2026-10-15 with `events:read`. Dump one event. | Is `event_properties.URL` the full destination with `vc`; is there a campaign identifier; is there a bot flag; is Clicked Email returned (not aggregate-only). | If URL or campaign fields are absent, tier T4 does not exist and cross-device attribution is unavailable (BR-11, BR-13). |
| E-5 | Webhook semantics. Place an order with a manual payment method, mark it paid later in the admin, and log every topic, `financial_status` and timestamp for `orders/create`, `orders/paid` and `orders/updated`; resend a paid webhook under a new webhook id; log cancel and refund order against paid. | Which event means paid for manual payment; cross-topic ordering; duplicate behaviour. | Changes what BR-19 calls paid and how much BR-60 and the reconciliation must carry. |
| E-6 | Funnel scale. Build funnels of 3, 5, 10 and 20 products with realistic titles and translations; check the 10,000-byte Function config margin on save and on sync; confirm the widget renders N and how it adds lines (one `add.js` with `items` or N calls); confirm every line receives the stamp; confirm the Function discounts only a complete bundle at N above 2; add the same product to two active funnels in one session; in native mode count the automatic discounts for a 20-item funnel. | Config bytes at each N; widget and Function behaviour; discount outcome for overlap; line stamping. | Sets the supported maximum N (BR-71) and the stamping size (BR-03); if the Function misbehaves above 2 the funnel limits change. |
| E-7 | Live order-state readability. In the dev store, with the app's real scopes, find and test the Admin API reads that expose: cancelled, refunds with quantities, financial status, fulfilment-order hold, fraud or risk recommendation and open disputes (a hold can be set by hand; dispute and risk states may need payments test data, otherwise rely on documentation and record that it is untested). Record latency. | Which states are readable and how quickly. | Any state that cannot be read is dropped from BR-20 and stays webhook-only, as a documented residual risk (BR-21). |

**Confirmations** (tune a parameter or promote a partial source; none changes the architecture)

| Id | Confirmation (exact) | Affects |
|---|---|---|
| C-1 | Place an order after landing with `?vc=T&utm_source=klaviyo`; query `order(id){customerJourneySummary{ready lastVisit{landingPage utmParameters{source campaign medium content} referrerUrl source}}}` at 0 s, 30 s and 5 min. | Whether tier T4J exists (BR-13) |
| C-2 | Safari and in-app persistence: on iOS and macOS Safari land with `?vc=T`, stamp an attribute, localStorage and a script cookie; return after 2 and after 8 days; inspect cookie expiry after a Klaviyo-redirect landing. Repeat from Mail, Gmail and Outlook in-app browsers. Settle the `cart` cookie lifetime conflict (91 versus 14 days). | TTL default and the expected unattributed rate (BR-04, BR-11) |
| C-3 | Post a 100 KB line property to `/cart/add.js` and a 5,000-character attribute to `/cart/update.js`; record accept or reject. | Stamp sizes (BR-03) |
| C-4 | In the Dev Dashboard, confirm the protected-customer-data level that includes email. | BR-94 |
| C-5 | Open the order-editing considerations help page and the webhook delivery-structure page directly (audit 2 saw only search summaries). | BR-63, section 3.2 |
| C-6 | Confirm the API version of the existing campaign webhook subscriptions (2025-01 or later for group ids; 2025-10 or later for `line_item_groups`). | Native bundle handling |
| C-7 | Confirm a `products/update` payload carries `tags` on the subscribed version. | BR-29 freshness |
| C-8 | Confirm a vip-tagged ACTIVE product is absent from `unlisted_products` after a sync. | BR-29 (confirms today's gap) |
| C-9 | Confirm whether bounces reach a mailbox or webhook, and the sending provider's daily and per-minute limits. | BR-75, BR-57 |
| C-10 | Confirm whether Shopify's privacy webhooks are implemented anywhere and whether this app type must implement them. | BR-93 |
| C-11 | Test `{{ email_message.id }}` rendering and what `utm_campaign` and `utm_id` contain by default. | Optional campaign-id carriers (BR-01) |
| C-12 | Look for documented limits on fulfilments per order, per-store automatic discounts, order-webhook payload size and order-edit line count. | Section 3.6 unknowns |
| C-13 | Confirm whether pixel requests can reach the app proxy or need a direct signed endpoint. | Tier T3 (BR-13) |

Legal review (not an experiment): footer and header wording, the checkout marketing opt-out, tracking pixel and storage consent (V5-2.2). Research, not legal advice.

---

## V5-5. Readiness verdict

**READY WITH CONDITIONS** for moving to implementation planning. **NOT READY** to start building the parts that depend on the open items below.

Why not simply READY: three client answers are missing and one of them (email classification) is a legal question; seven experiments could change the design and none has been run because no dev store was available; and the contract changes behaviour that exists today, which the client has not yet seen. Why not NOT READY: the delivery model (product-level eligibility, one unit per product, three-step chain, held not failed, snapshot classification) is decided, consistent after this pass, and independent of most open items, so planning can start now for those parts.

**Conditions**

1. **Client must decide (BLOCKING-OPEN, 3):** BR-76 email classification with a legal read (recommended: Option A); BR-50 a named owner and deputy for the held and findings queues; BR-51 who authors the default bodies, in whose voice and by when (the launch gate). BR-76 blocks the email frame and any consent design; BR-50 and BR-51 block go-live.
2. **Client must confirm the RECOMMENDED-DEFAULT rules** that are commercial or customer-visible (about 72 rules need an answer in one working session; V5-2.1 lists who confirms each). The ones most likely to be contested: TTL, last click and pause meaning (BR-04 to BR-06), not hiding accelerated checkout (BR-10), accepting the undercount (BR-11), the live check and dispute policy (BR-20, BR-21), un-tagging versus taking a reading off sale (BR-30), quantity, duplicates and repeat purchase (BR-37 to BR-39), the native-bundle parent exception (BR-41), the hold SLA (BR-49), the sending window and volume (BR-52 to BR-56), refund policy after send (BR-61), the revenue headline (BR-83), gifting and recipient (BR-74), retention (BR-92).
3. **Experiments that can change the design must be run first, in this order of leverage:** E-1 (link survival) and E-3 (checkout paths) before the storefront capture design is frozen; E-2 before bundle handling is frozen (and only if the PDP product might be a native bundle); E-5 before BR-19 and BR-60 are promised; E-7 before BR-20 is promised to the client; E-6 before a maximum N is promised; E-4 before cross-device attribution is promised.
4. **Sign-offs required:** the owner signs the v5 rulebook as the contract; the client signs the coverage wording (BR-73) and roles (BR-88); a legal adviser reviews BR-09, BR-76, BR-77, BR-92 and BR-93 (research, not legal advice).
5. **Behaviour changes from today must be accepted by the client.** The contract changes, among others: a refunded, held or disputed order no longer gets the reading (BR-20, BR-21); a partial-quantity refund no longer cancels a reading (BR-59); a refund before paid is honoured (BR-60); a missing template or email holds instead of failing or ignoring (BR-24, BR-43, BR-48); one email per product instead of per line and quantity ignored (BR-36 to BR-38); an unlinked VIP product is delivered (BR-27, BR-29); sends move inside a daytime window and are spaced (BR-52 to BR-55); the default promotional footer disappears from delivery emails if Option A is chosen (BR-76).

**What is not established (do not overstate).** Whether `vc` survives Klaviyo click tracking; whether line properties or attributes survive Shop Pay and Buy it now; whether a native-bundle order has a parent line and what `line_item_groups` carries; whether Klaviyo's Clicked Email event exposes the URL and campaign; whether fraud hold and dispute state are readable with the app's scopes; whether the funnel widget and Function work above 2 products; whether bounces can be received; the sending provider's limits; whether privacy webhooks are required. The sources audit read only the first 270 lines of the report and used search summaries for some rows (marked where relied on). The ICO analysis is research from public guidance, not legal advice. Legal analysis of the click-token storage and the open-tracking pixel is incomplete.

**Not in this document by instruction:** implementation steps, task breakdown and effort estimates. Section 9 is historical sizing from earlier revisions and has not been re-baselined for v5.

---

## 1. Executive summary and recommendation

### 1.1 What the code actually does today (and why the question is partly mis-framed)

1. The "custom URL" is a legacy Shopify cart permalink carrying a hidden line-item property `_campaign_key` (`CampaignLinkGenerator.php:38-42`). It is one link per (campaign, product). The order webhook reads that property off each order line (`CampaignOrderPaidHandler.php:213-246`).
2. The "automated response on delivery" is **not** triggered by any Shopify delivery event. The product is a digital/email reading. After payment the middleware schedules a send at a random time 3-7 days out (or 1-24 hours with a same-day shipping upgrade) (`ShippingScheduleResolver.php:34-62`, `config/campaign_email.php:95-119`), sends a pre-generated HTML response itself over SMTP (`SendCampaignEmailJob.php:81`), then fulfils the Shopify line item with `notify_customer=false` (`MarkCampaignOrderFulfilledJob.php:60-62`). So "delivery" means "delivery of the digital product by email, on a schedule the middleware owns".
3. The Klaviyo email is built and sent entirely by hand in Klaviyo. There is no live Klaviyo integration in the campaign flow (`docs/Campaign-Klaviyo-Integration-Enhancement-Research.md`). `marketing_campaigns.klaviyo_campaign_id` is a free-text note.
4. The repo contains **no storefront code**: no Liquid, no theme app extension, no web pixel, no `shopify.app.toml`. The theme blocks, the Discount Function and the funnel widget live in another repo (`docs/domain/bundle-funnels/CONTEXT.md`, `config/bundles.php:35`, `app/Http/Controllers/Bundles/BundleWebhookController.php:12`). The **backend** of the Scott Bundles app is in this repo and can be changed (5.7).
5. There are **two different bundle systems** here, and they behave differently on an order (2.5): Funnels (separate plain lines, discount by Function, `_zb_funnel` property) and legacy fixed Bundles (native parent product with components).
6. **Delivery eligibility is currently coupled to the campaign link.** The paid handler looks only at lines whose product has a `campaign_products` row (`CampaignOrderPaidHandler.php:75-81`) and fails any line whose `_campaign_key` does not resolve. A paid VIP product that is not linked to the clicked campaign is silently ignored or failed **[v5, precisely: if no line has a `campaign_products` row the whole event is `ignored('no_matching_product')`; if some lines have one, the unlinked lines are skipped with no record, `CampaignOrderPaidHandler.php:79-81`, `:136-138`]**. That coupling, not attribution, is the root of the "P1 linked, P2 not" deadlock.

### 1.2 Recommendation (opinionated)

**Do not rebuild the whole pipeline. Rebuild the front half (link, capture, attribution), decouple delivery eligibility from the campaign link, and keep the back half (inbox, delivery lifecycle, scheduler, mail, fulfilment).** The back half is well engineered and is what ADR 0023 invests in.

Concrete shape:

1. **Admin link** = plain PDP URL with one opaque parameter, e.g. `https://{store}/products/{handle}?vc={campaign_token}`, where `campaign_token` is a short non-guessable token per (campaign, product) pairing (not the human `campaign_key`). Klaviyo's own UTM settings are enabled for reporting only (3.1).
2. **Capture on the storefront** with an app embed block from the existing Scott Bundles theme app extension: read `vc` on landing, write a click record to our app proxy, store `{token, ts, visitor_id}` locally, stamp the cart as a **cart attribute map**. The funnel widget stamps the same token on the lines it adds and calls the same stamp helper before redirecting to the cart (5.7).
3. **Attribution produces per-order evidence**, frozen at order time, from an append-only click ledger with a strict tier order: cart attribute, line property, web-pixel echo, Klaviyo "Clicked Email" lookup, admin repair (ADR 0005 preserved).
4. **Delivery eligibility is per product, never per campaign link and never per bundle.** Every order line whose product is a **VIP campaign-flow product** (in the VIP registry and not an automation-enabled Reading Product) becomes its own delivery unit and gets its own email. The campaign link only selects the template **variant**. Two VIP products in one order produce two emails; one VIP plus one non-VIP produces one email and the other item is fulfilled normally; no VIP product produces no delivery but the order is still attributed for reporting.
5. **Template resolution is a chain, evaluated at send time**: campaign-specific body for (C, product), else the product's default body (delivery still attributed to C, `template_source=product_default`), else the unit is **held** (**[v5: the optional generic VIP body step was removed, BR-43]**) in an admin "needs template" queue (held is not failed, no pager) and released automatically once a template exists. **(rev 3) Step 2 does not exist in code today** (no product-level body is stored anywhere; a missing campaign body is a hard failure) and must be built; who authors the default bodies for existing VIP products is the new open item Q19.
6. **Keep the middleware as the sender and scheduler** of the delivery email. Optionally mirror each delivery to Klaviyo as a custom event for reporting (5.4).
7. **"VIP product bought with no campaign context" is a first-class outcome**, not a failure. It still gets the product default email. Today it creates a `failed` delivery and pages an admin (`CampaignOrderPaidHandler.php:148-169`).
8. **Make late changes safe by construction, then add guardrails.** Funnels and campaign links can change at any time. Invariants (5.6.1) ensure no late change can cause a paid VIP product to go undelivered; guardrails (coverage report, bidirectional hooks, scheduled audit) make sure the delivered email is the **intended** variant, not just *a* variant.
9. **Small, targeted bundle-app changes** (5.7) remove dependence on undocumented Shopify behaviour and give the coverage report its funnel-to-product lookup.
10. **(rev 3) Scope: guardrails touch only VIP campaign-flow products.** P1/P2 in a funnel or bundle can be a VIP reading, a normal reading or any other product, now or later. Checks, warnings and hard blocks apply only to products with `is_vip = true` and no automation-enabled `EmailReadingProduct` row. All other products are never blocked, and funnels or bundles containing them are never warned about; each is served by its own flow. Routing is decided at order time and snapshotted (5.2.10).

### 1.3 Biggest risks, ranked

1. Shop Pay and "Buy it now" accelerated buttons **do not support cart attributes** [V-help] (3.3). The PDP is exactly where those buttons live. Mitigation is a deliberate product decision (hide them on attributed sessions) plus the Klaviyo-click fallback tier. Under revision 2 this risk only affects **which template variant** is used, never whether the email is sent.
2. **Registry accuracy** is now the single point that decides delivery **[v5: BR-29 makes widening to any status and the stale-row recheck mandatory]**: the VIP registry is built from `status:unlisted` products only and refreshed hourly (5.8 #1). A newly tagged product, or a listed VIP product, is invisible until fixed.
3. Safari caps script-written storage and cookies (7 days idle, 24 hours after tracker-style link decoration) [V]. Attribution TTL must be designed around that, and server-side tiers matter. Same impact as #1: template variant only.
4. Whether line properties on a native bundle parent reach component lines is **unstable**, not merely undocumented [LEAD: propagated and reverted in 2025, reported again 2026-02]. Never use it as a carrier.
5. "Delivery email" content: the ICO treats a message with any promotional element as direct marketing in full [V-help via search summary]. Scott's wording and consent basis need a stakeholder decision (open question Q7).

---

## 2. Current-state review (Phase 1)

### 2.1 Data model (as built)

| Table | Key columns | Source |
|---|---|---|
| `marketing_campaigns` | `campaign_key` unique string, `name`, `klaviyo_campaign_id` nullable (soft link), `status` (draft/active/completed/archived) | `database/migrations/2026_07_17_090000_create_campaign_email_tables.php`, `app/Models/MarketingCampaign.php:19-24` |
| `campaign_products` | `marketing_campaign_id`, `shopify_product_id` (indexed), `shopify_variant_id`, unique `(campaign, product)`, email content fields (`header_image`, `email_content`, `email_footer`, `prompt_template`, `formatting_contract`, `email_subject`, `model`, `max_tokens`) | same migration + `2026_07_17_091500...`, `2026_08_26_081612...`; `app/Models/CampaignProduct.php:11-24` |
| `campaign_product_responses` | unique `campaign_product_id`, HTML body, `source` ai/manual | `app/Models/CampaignProductResponse.php` |
| `campaign_deliveries` | `shopify_order_id`, **unique `shopify_line_item_id`**, `campaign_product_id` nullable, `customer_email`, `status` (pending/generated/sending/sent/failed/cancelled), `scheduled_at`, `expedited_at`, `fulfilled_at`, claim token, `send_history`, tracking/open columns | `2026_07_17_120000_create_campaign_deliveries_table.php`, later lifecycle/tracking migrations, `app/Models/CampaignDelivery.php:14-56` |
| `unlisted_products` | `shopify_product_id`, `variants` json, **`is_vip` snapshot of the `vip` tag**, `is_published`, email **frame** fields only (`header_image`, `email_content`, `email_footer`; prefill, never applied at send time, no body). **No `handle` column.** | `app/Models/UnlistedProduct.php:11-23` |
| `shopify_webhook_events` | generic inbox: endpoint, topic, order id, webhook id (dedup), payload, status | `app/Services/Shopify/Webhooks/WebhookInbox.php:35-48` |
| `funnels`, `funnel_items`, `funnel_orders`, `funnel_stats`, `bundles`, `bundle_components`, `bundle_map_prices` | Scott Bundles app | `database/migrations/2026_10_19_1000*` |

There is **no table that records a click, a visit or an attribution decision**. Attribution is implicit in one nullable FK on the delivery row.

### 2.2 Link generation and token scheme

- `CampaignLinkGenerator::generate()` returns `https://{shopify.store_domain}/cart/{variant_id}:{qty}?properties={rawurlencode(base64(json({"_campaign_key": key})))}` or `null` when the pairing has no variant id or the campaign has no key (`app/Services/CampaignEmail/CampaignLinkGenerator.php:26-43`).
- The "token" is the human, guessable `campaign_key` slug (unique, admin-chosen). There is no signature, no expiry, no per-recipient token. Anyone who knows or guesses a key can forge attribution; the only barrier is that the campaign must be `active` and linked to the product (`CampaignOrderPaidHandler.php:227-239`). The impact is limited to triggering a free copy of the pre-generated response (it requires an actual paid order), so this is low severity, but it is a real property of the scheme.
- Admin copy UI: `MarketingCampaignController::show` builds one link per campaign product (`MarketingCampaignController.php:53-58`), rendered with a copy button in `resources/views/admin/marketing_campaigns/show.blade.php:217-224`.
- Test: `tests/Unit/Services/CampaignEmail/CampaignLinkGeneratorTest.php`.
- Legacy-ness: Shopify calls cart permalinks a legacy feature with no new features planned, and says the successor does not yet support cart notes, cart attributes or line item properties [V: https://shopify.dev/docs/apps/build/checkout/create-cart-permalinks, from the 2026-11-17 note]. This independently argues against investing further in the permalink.

### 2.3 Redirect to checkout

No middleware redirect exists. The link is a Shopify-hosted permalink that adds the variant and lands on checkout. No draft order, no Storefront API cart, no short link. The middleware is not in the click path at all, which is why it records nothing about clicks.

### 2.4 Order to campaign matching, webhooks, delivery, fulfilment

| Step | Behaviour | Ref |
|---|---|---|
| Subscriptions | `orders/paid`, `orders/updated`, `orders/cancelled` (+ refunds) to three isolated endpoints, `shopify.hmac:campaign_email` | `routes/webhook.php:46-56` |
| HMAC | Optional; **disabled by default** (`CAMPAIGN_EMAIL_HMAC_ENABLED=false`) | `config/campaign_email.php:166` |
| Intake | Store first, dedup by endpoint + `X-Shopify-Webhook-Id`, 5xx on store failure, async processing | `WebhookInbox.php:25-72`; ADR 0023 |
| Handler | Loop `line_items`; `CampaignProduct` lookup by `product_id`; require `unlisted_products.is_vip`; reject if also a Reading product; resolve pairing | `CampaignOrderPaidHandler.php:62-146` |
| Attribution | Reads only `line.properties[_campaign_key]`; then unknown key / inactive campaign / no pairing / no response each fail safe | `CampaignOrderPaidHandler.php:213-246` |
| Schedule | One random `scheduled_at` per order; same-day upgrade by shipping title match | `CampaignOrderPaidHandler.php:109-121`; `ShippingScheduleResolver.php` |
| Delivery rows | `firstOrCreate` keyed by `shopify_line_item_id` (idempotent) | `CampaignOrderPaidHandler.php:149,173` |
| Failure | `failed` row + `NotifyCampaignFailureJob`; never retried, never fulfilled; admin may re-pair (ADR 0005) | `CampaignOrderPaidHandler.php:148-169` |
| Dispatch | Scheduler claims due rows every minute; immediate send job bound to claim token | ADR 0023; `CampaignDeliveryLifecycle.php:46-125` |
| Send | `Mail::to(...)->send(new CampaignEmailMail($delivery))`, delivery proof, open pixel | `SendCampaignEmailJob.php:81`; ADR 0026 |
| Fulfil | Per line item, after `sent`, `notify_customer=false` | `MarkCampaignOrderFulfilledJob.php:37-66` |
| Cancel/refund | Cancels unsent (`pending`, `generated`) deliveries for the order or for refunded line ids (quantity ignored); only `orders/cancelled` throws to retry when paid is not processed, a refund before paid is lost (`:53-55`, `:98-109`) **[v5: BR-59, BR-60]** | `CampaignOrderCancelledHandler.php:31-110` |
| Same-day upgrade | `orders/updated` pulls unsent sends forward; throws until paid processed | `CampaignOrderUpdatedHandler.php:34-100` |

### 2.5 Bundle handling in the repo (two systems, plus what the bundle app code shows)

1. **Funnels** ("Scott Bundles" embedded app; tables `funnels`, `funnel_items`, `funnel_orders`, `funnel_stats`). A funnel is a set of Offer Items (variant + qty + discount) with a trigger (all products, cart value, chosen products, collections, tags) and placements (product page, cart page). Active funnels are written to one app-owned metafield that the storefront widget reads (`FunnelSyncService::publishConfig`, `app/Services/Funnels/FunnelSyncService.php:287-318`; item shape `storefrontFunnel`, `:296-340`). The discount is one automatic app discount per funnel run by a Shopify **Discount Function** (`bundle-discount`), applied "only when the whole bundle is in the cart"; fallback `BUNDLE_DISCOUNT_MODE=native` (`config/bundles.php:50-59`; `FunnelSyncService.php:143-206 (config now built by `FunnelService::functionConfig`, `:267`)`). Order lines are **ordinary product lines**; the widget (other repo) adds them and tags them with hidden `_zb_funnel` / `_zb_placement` properties, attributed on `orders/create` (`FunnelTrackingService.php:58-114`, `BundleWebhookService.php:35`). Storefront events arrive through the signed proxy `/apps/scott-bundles/events` (`routes/shopify-app.php:83-89`, `ProxyController.php`).
2. **Legacy fixed Bundles** (`BundleSyncService`): a native Shopify fixed bundle, parent product (tag `scott-bundle`) with `productVariantComponents`, `requiresComponents: true` (`BundleSyncService.php:13-21`, `:378-454`). "Shopify expands the parent into its component variants at checkout, so the order carries the component SKUs." Bundle parents are promoted on component product pages through the product metafield `scott_bundle.offers` (`BundleOfferService.php:23-35`, `Bundle::offerTargetProductIds` `app/Models/Bundles/Bundle.php:96-110`). A cart-transform registration route exists (`routes/shopify-app.php:35`, `BundleSetupService.php:85-95`) but it registers the app's **no-op** function; there is **no `lineExpand` logic in this repo**. Whether fixed bundles created this way expand natively or need a Cart Transform function is not stated by Shopify's fixed-bundle page [U: https://shopify.dev/docs/apps/build/product-merchandising/bundles/add-variant-fixed-bundle]. Check the function repo.
3. **Funnel and Bundle are mutually exclusive by construction.** Funnel validation rejects an offer item whose product carries the `scott-bundle` tag ("an old bundle product and can't be used in a funnel", `FunnelService.php:78`, `BundleCatalogService.php:175-178`). A Shopify-native bundle created by the Shopify Bundles app (not tagged by us) would **not** be caught by that check [I]. Shopify also states nested bundles are not supported and only the app that assigned components can manage them [V: https://shopify.dev/docs/apps/build/product-merchandising/bundles/add-variant-fixed-bundle].
4. **Funnel items have no stable identity.** `FunnelService::save` deletes and recreates all items on every save (`FunnelService.php:399`, drafts `:467`), and `funnel_items.product_id` is a Shopify **GID string** (`2026_10_19_100009_create_funnels_tables.php:46`) while campaign products use numeric ids (`CampaignProduct.shopify_product_id`). Any cross-module lookup must normalise through `Gid::toId` and key on `(funnel_id, variant_id)`, never on `funnel_items.id`. **[v5: since ADR 0031 items are grouped by product (Offer Product). In `dropdown` mode a product is one Offer Product per funnel; in `separate` mode (the default) the same product can still be several lines. Delivery is one unit per product either way, BR-71, BR-36.]**
5. **Funnels are soft-deleted** (`Funnel` uses `SoftDeletes`) and order tracking reads `withTrashed()` (`FunnelTrackingService.php:38,82`), so a deleted funnel does not erase its order ledger. `funnel_orders` is one row per (funnel, order), not per line (`2026_10_19_100009...:76-88`).
6. `grep` for `line_item_groups`, `sales_line_item_group_id` and `lineItemGroup` in `app/` finds **nothing**. The campaign handler is entirely unaware of bundle parent/child structure.

**The owner's scenario maps to Funnels** (separate plain lines): the widget shows "P1 + P2, Add & Go to cart", so P1 and P2 become two ordinary lines. Whether P1 itself, as the PDP product, is a Shopify-native bundle of the four experiences ("ALL 4") is **[U]**. Funnel validation implies it is a plain product (it is an offer item), but a bundle made with the Shopify Bundles app would pass that check. Experiment: query `productVariant(id){requiresComponents productVariantComponents(first:10){nodes{productVariant{id}}}}` for P1 (section 10 #2). The design in 5.2 handles both outcomes.

### 2.6 Email reading / history

The older Email Reading Automation flow is the production sibling (`docs/domain/email-reading-automation`). It is isolated by ADR 0001, shares only `shopify_webhook_events` and `ShippingScheduleResolver`, and must not be touched. The routing between the two flows is the `vip` tag snapshot (`CampaignOrderPaidHandler.php:85-96`).

### 2.7 What breaks under the new requirements

| # | Assumption in current code | Why it breaks on a PDP-first flow | Severity |
|---|---|---|---|
| 1 | Campaign identity rides on the order line as `_campaign_key`, put there by the permalink | A PDP add-to-cart is done by the theme form or our widget. The property is never set unless storefront code sets it. | Blocker |
| 2 | Link goes straight to checkout, so click-to-order is one hop | Click and order are now separated by browsing, cart, time, devices. Nothing records the click. | Blocker |
| 3 | A missing key means a bad link, so fail loudly and page an admin | Organic purchases of VIP products (reachable by URL) will be indistinguishable from failures. Alert fatigue, and real failures get lost. | High |
| 4 | Matching unit is `line_items[].product_id` vs `campaign_products.shopify_product_id` (`CampaignOrderPaidHandler.php:75-81`) | Two defects. (a) A VIP product with **no** `campaign_products` row never matches, so a paid VIP companion (P2) is ignored: the deadlock. (b) A native bundle has **no parent order line** [LEAD, staff], so a registered bundle **parent** matches nothing: `ignored('no_matching_product')`, a silent miss. | Blocker |
| 5 | One delivery per `shopify_line_item_id`, only for campaign-registered products | Needs a unit model that covers every VIP product line (plain, funnel, native component) and a parent unit for a VIP native-bundle parent. N component lines must not become N emails when a VIP parent covers them (5.2.3). | High |
| 6 | One link per product because permalink properties attach to the first product only (ADR 0002) | Premise disappears. Cart attribute map or widget-set per-line properties replace it. ADR 0002's rejection of cart attributes ("order-wide") needs an amending ADR. | Medium (doc) |
| 7 | `campaign_key` is the public token | A human slug in a public PDP URL is guessable and leaks the campaign name to customers. Needs an opaque token. | Medium |
| 8 | No product handle stored | PDP URL needs `/products/{handle}`. `unlisted_products` has no handle. | Low |
| 9 | Cancellation/refund maps refunded line ids to deliveries; `assertDeliveriesNotPending` only considers orders containing campaign-registered products (`CampaignOrderCancelledHandler.php:73-90`, `CampaignOrderUpdatedHandler.php:69`) | Under product-level eligibility these guards must test the **VIP registry**, not `campaign_products`, or a cancel of an order with an unlinked VIP product arriving before `orders/paid` is lost. Group units need a member-line map for refunds. | Medium |
| 10 | Webhook HMAC optional and off by default | Attribution now carries more weight; unauthenticated webhooks can inject attributed orders. Make HMAC mandatory. | Medium |
| 11 | `orders/paid` carries everything needed | Cart attributes appear as `note_attributes` in payload samples [V, field present; mapping sentence not found, U]; Shopify's own journey data is not reliably in the payload [U]. | Medium |
| 12 | Attribution loss only from broken links | New loss modes: JS blocked, storage cleared, Shop Pay, cross-device, consent. Expect a nonzero baseline unattributed rate. | Expectation setting |
| 13 | A missing `_campaign_key` is a delivery failure (`CampaignOrderPaidHandler.php:148-169`) | Delivery must not depend on attribution at all. Missing evidence selects the default template; it never blocks or fails. | Blocker |
| 14 | **(rev 3, verified across the codebase)** No product-level reading text exists. `UnlistedProduct` holds only the email frame (`UnlistedProduct.php:15-17`, form `_form.blade.php:25-54`, "suggested defaults only" at `:28-30`, prefilled onto the campaign link form `CampaignProductController.php:274-285`, not applied at send time). The body lives only in `campaign_product_responses` via `CampaignProduct::response()` (`CampaignProduct.php:40`); AI prompt, subject and model are columns on `campaign_products`. Built-in default intro/footer copy (`CampaignEmailMail.php:75-98`) covers the frame, **not the body**. A missing body fails hard: `CampaignOrderPaidHandler.php:241-243` returns "no response generated for pairing"; `SendCampaignEmailJob.php:68-76` marks the send failed and notifies. The normal Reading flow (`EmailReadingProduct`) builds a per-customer `ai_response` (`EmailReadingMail.php:56`) and cannot serve as a fallback. | The "product default" step of the template chain **does not exist and must be built** (5.2.4, 7.1). Authoring the bodies is content work (Q19). | High |
| 15 | `campaign_products` delete sets `campaign_deliveries.campaign_product_id` to NULL (`nullOnDelete`); `dispatchDue` and `overdueCount` skip NULL rows (`CampaignDeliveryLifecycle.php:50`, `:487`), so orphaned pending rows are never claimed, never fail and never alert. **[v5: rev 1-4 said the send job fails them; that is wrong, `SendCampaignEmailJob.php:68-76` runs only for claimed rows. `CampaignProductController::destroy` has no guard.]** | Unlinking after orders exist is unsafe today. Needs a guard, the late-resolving chain (5.6) and an invisible-unit check (BR-65, BR-66). | High |
| 16 | VIP registry = `status:unlisted` products, hourly (`list_unlisted.graphql:2`, `routes/console.php:76-79`) | Registry is now the delivery gate. A listed VIP product, or one tagged within the last hour, is invisible (5.8 #1). | High |

### 2.8 What the existing code supports for N products (rev 4; rewritten in rev 5 for ADR 0031)

Question: how many products can one funnel or bundle hold today, and what breaks for N > 2? Rev 4 answered from the repo on 2026-12-02. ADR 0031 (accepted 2026-12-03, commits `bd70519` to `f3dbb15`) changed the funnel rules afterwards, so every funnel figure below was re-read against HEAD `f3dbb15` on 2026-12-04. The campaign-side facts are unchanged.

**Supported N today**

| Surface | N supported | Source |
|---|---|---|
| Funnel products (Offer Products) | **At least 2 distinct products, at most 20** (`bundles.funnel.max_products`). Variants of one product count once. | `FunnelService.php:179-186`; `config/bundles.php:72` |
| Funnel variants (Offer Items) | At most **100** in one funnel, all products together (`bundles.funnel.max_items`) | `app/Http/Requests/ShopifyApp/FunnelRequest.php:51`; `FunnelDraftRequest.php:48`; `config/bundles.php:73` |
| Quantity per item | 1 to 99; optional `max_quantity` up to 999 (at least the bundle quantity) | `FunnelRequest.php:53-54`; `FunnelService.php` max-quantity check (near `:70-72`) |
| Funnel minimum | 2 different products. One product at quantity 2 is **no longer** a valid funnel; this replaces the rev 4 rule "total quantity at least 2" | `FunnelService.php:179-181`; ADR 0031 decision 6 |
| Duplicate handling | The same variant twice is an error. Mode `dropdown`: a product is at most one Offer Product per funnel (the shopper picks one variant). Mode `separate` (the **default**, and forced when the discount mode is not `function`): one line per variant, all required, so the same product can still be several lines | `FunnelService.php:205`; ADR 0031 decisions 1, 2, 5; `config/bundles.php:74` |
| Discount Function config size | At most **10,000 bytes** (`bundles.funnel.function_config_max_bytes`), enforced on save and on sync (sync throws `ShopifyApiException`); Shopify does not pass a larger metafield value to a Function [V] | `config/bundles.php:76`; `FunnelService.php:326`; `FunnelSyncService.php:208-227`; test `tests/Feature/ShopifyApp/FunnelFunctionConfigSizeTest.php` |
| Legacy Bundle components | 1 to **30**, quantity 1-99; unique `(bundle_id, shopify_variant_id)` | `config/bundles.php:79-82`; `app/Http/Requests/Bundles/BundleRequest.php:38,40`; `2026_10_19_100002_create_bundle_components_table.php:28` |
| Bundle component sync | Reads up to 50 existing components, so the 30 cap is safe | `BundleSyncService.php:387` |
| Trigger products | Up to 250 products, 100 collections, 50 tags | `FunnelRequest.php:63,68,71` |
| Funnel stock | Minimum over Offer Products of the best variant's stock (dropdown aware) | `FunnelService.php:350-363` |
| Variant lookup | Chunked by 100 | `BundleCatalogService.php:77` |
| Funnel order tracking | Loops every line, one `funnel_orders` row per (funnel, order), recorded on `orders/create` | `FunnelTrackingService.php:62-111`; `2026_10_19_100009_create_funnels_tables.php:76-88` |
| Function discount payload | Config built by `FunnelService::functionConfig` (`:267`) and emitted as `offer_products` plus the flat `items` | `FunnelSyncService.php:143-206` |

The binding limit on N is no longer 20. It is the 10,000-byte Function config, which titles and translations consume quickly; the real maximum per funnel must be measured (experiment E-6, rule BR-71). Item ids are still not stable (items are deleted and recreated per save, `FunnelService.php:399`, `:467`).

There is no `count == 2`, `P1/P2` or "pair" assumption anywhere in the funnel or bundle code.

**Where N > 2 breaks existing code or the rev 3 design**

| # | Location | Problem at N > 2 | Severity | Fix in |
|---|---|---|---|---|
| 1 | `CampaignOrderPaidHandler.php:112-121`, reused by every line in the loop `:126-189` | All units of an order share one `scheduled_at`. N emails to the same customer are claimed in one dispatcher run (`CampaignDeliveryLifecycle.php:46-70`, batch 100, `config/campaign_email.php:202`). There is no per-customer spacing or throttle (`grep` of `app/Jobs/Campaign` finds none). A test pins the shared schedule (`CampaignPaidWebhookControllerTest`). | High (deliverability, customer experience) | 5.9.9, BR-54, BR-55 |
| 2 | `CampaignOrderPaidHandler.php:148-169` | A `NotifyCampaignFailureJob` is dispatched per failed line: N failures give N admin emails. | Medium | 5.9.9, BR-90 |
| 3 | `CampaignOrderPaidHandler.php:149,173` | Identity is `shopify_line_item_id` (unique). The same product on two lines (two variants in `separate` mode, or lines split by differing properties such as `_zb_funnel`) gives two identical emails; quantity is ignored. | Medium | 5.9.6, BR-36 to BR-38 |
| 4 | `CampaignOrderPaidHandler.php:75-81` | The product pre-filter is `campaign_products` based (already replaced in 5.2); at N it is a single `whereIn`, which is fine. | n/a (already in rebuild) | 5.2.2 |
| 5 | `MarkCampaignOrderFulfilledJob.php:62` | One `fulfillLineItems` call per unit. With staggered sends there are N fulfilments per order; the order sits partially fulfilled until the last unit. Shopify's cap on fulfilments per order is not documented [U]. | Low | 5.9.8, BR-42 |
| 6 | `FunnelSyncService.php:72-141` (native mode: `discountGroups` `:72`, `createDiscounts` `:100`) | Discounts are grouped by `type:per-unit value` and the minimum requirement is the **group's** summed quantity. With N items the "whole bundle" condition does not exist; an item with `none` is excluded from every group; one automatic discount per distinct group, so N = 20 with 20 distinct values means up to 20 automatic discounts from one funnel, while the code comment puts Shopify's per-store cap at about 25 (`:253`, [U]). ADR 0031 decision 5: `dropdown` needs the `function` discount mode, so native-mode funnels are `separate` only. Function mode is documented as "complete bundle only" (`config/bundles.php:51-60`) but the Function code is not in this repo [U]. | Medium (funnel app, not delivery) | 5.9.12, experiment E-6 |
| 7 | `FunnelSyncService.php:287-318` (`publishConfig`) and the Function config | One JSON metafield holds every active funnel (storage limit 128 KB [V]). **[v5]** The binding limit is the Discount Function config: at most 10,000 bytes per read [V], enforced on save and on sync, so it fails loudly instead of silently. | Medium (funnel size) | 5.9.12, BR-71 |
| 8 | `FunnelService.php:399`, `:467` | Items are deleted and recreated per save, so "added the 3rd or 4th item later" cannot be diffed from item ids; the diff must use the product-id sets before and after. | Medium | 5.9.5 |
| 9 | rev 3 5.6.3 #3-4, 5.6.4, B6 | Wording and interfaces assumed "the companion" (singular). With N there can be several uncovered VIP members; the advisor must take a list and the warning must list all. | Medium | 5.9.10 |
| 10 | rev 3 5.2.3 unit key `line:{id}` | Needs a product-level key to avoid duplicate emails for the same product (item 3). | Medium | 5.9.6, BR-36 |
| 11 | rev 3 5.1 capture protocol | Stamping was described for "every line it adds" but the cart attribute shape was not sized for N. | Low | 5.9.13, BR-03 |

Not verifiable here (other repo): whether the widget handles N > 2 in the offer UI, how it adds N lines (one `add.js` call with an `items` array or N calls), and whether the Discount Function handles N > 2 and overlapping funnels. These are experiment E-6 in V5-4.2 (rev 4 checks #14 and #15).

---

## 3. Platform facts (Phase 2)

### 3.1 Klaviyo

| Fact | Label | Source |
|---|---|---|
| Klaviyo can append UTM parameters to HTTP/HTTPS links in a message. `utm_source` and `utm_medium` are required; `utm_campaign`, `utm_id`, `utm_term` optional; account defaults live in Settings > Other > UTM tracking with separate campaign/flow values; up to 5 custom UTM parameters; message-level overrides do not change when globals change. Default `utm_medium` became "Message type" on 2025-06-02. | V-help | https://help.klaviyo.com/hc/en-us/articles/115005247808 |
| What `utm_campaign` and `utm_id` contain by default (campaign name vs id) is not stated on the official page. | U | same; LEAD: https://help.getklar.com/en/articles/7169107-url-parameters-for-klaviyo |
| With email-to-website tracking on, Klaviyo adds an encrypted `_kx` parameter to site links. The on-site script sends it to Klaviyo to identify the visitor; the `__kla_id` cookie then holds an encrypted exchange token that only Klaviyo can decrypt. Cookie set for 2 years but browsers shorten it; Safari deletes JS-set cookies after 7 days without interaction and applies a 24-hour expiry after navigation from a known tracker to a URL with query parameters. | V-help | https://help.klaviyo.com/hc/en-us/articles/360034666712 |
| **There is no documented template tag for campaign id or campaign name** that can be put in a button URL. Documented families: organization, person, event (flows only), lookup filter, unsubscribe/web-view/manage-preferences. | V-help / V | https://help.klaviyo.com/hc/en-us/articles/115005084927 ; https://developers.klaviyo.com/en/docs/django_message_design |
| Community reports `{{ email_message.id }}` renders the campaign or flow message id. Not confirmed by Klaviyo docs. | LEAD | https://community.klaviyo.com/developer-group-64/campaign-and-flow-message-id-template-variable-16071 |
| Shopify integration metrics: Checkout Started, Placed Order, Ordered Product, Fulfilled Order, Fulfilled Partial Order, Cancelled Order, Refunded Order, Confirmed Shipment, **Delivered Shipment**, Marked Out for Delivery. There is no "Order Delivered" metric; shipment events sync only where Shopify provides them (certain carriers). | V-help | https://help.klaviyo.com/hc/en-us/articles/115005080447 |
| The documented Placed Order property list does not include note attributes, line item properties, landing site or an attributed-message id. | U (absence) | same page; check a live event |
| Attribution is Klaviyo-side, last-touch, default 5 days for email open/click; window starts when the profile receives the message; attribution settles within about 3 hours of event receipt. | V-help | https://help.klaviyo.com/hc/en-us/articles/1260804504250 |
| Reporting API needs a `conversion_metric_id` for conversion statistics. Query Metric Aggregates can filter/group on `$message`, Campaign Name, URL, `$attributed_flow/message/variation`. | V | https://developers.klaviyo.com/en/reference/reporting_api_overview ; https://developers.klaviyo.com/en/docs/supported_metrics_and_attributes |
| `GET /api/events` can filter by metric id, profile id, datetime; cursor pagination; 350/s burst, 3,500/min steady; scope `events:read`. Matching a Clicked Email event by its `URL` property is not confirmed from an official page. **[v5: custom metrics are not supported in the `metric_id` filter [V, audit 2], so our own mirror events cannot be read back this way, BR-85.]** | V / U | https://developers.klaviyo.com/en/reference/get_events |
| Latest GA API revision is **2026-10-15** (earlier GA: 2026-07-15, 2026-04-15, 2026-01-15); no newer revision listed on 2026-12-02. Lifecycle: stable year 0-1, deprecated year 1-2, retired after 2. Repo pins `2025-04-15` (`config/services.php:47`), which is already past one year and enters retirement in April 2027. 2026-10-15 is a breaking change for the Campaigns API (campaign becomes a container, no channel). We do not call the Campaigns API in this flow. **Re-verified 2026-12-02.** | V | https://developers.klaviyo.com/en/docs/changelog_ ; https://developers.klaviyo.com/en/docs/api_versioning_and_deprecation_policy |
| `POST /api/events`: JSON:API body, metric name, profile (email), properties required; optional `time`, `value`, `unique_id`, `backfill`. `unique_id` dedupes per profile+metric (first wins); without it, dedupe is one event per profile+metric per second. 202 response means accepted, not processed. `backfill: true` records without triggering flows. | V | https://developers.klaviyo.com/en/reference/create_event |
| Rate tiers: XS 1/s 15/min, S 3/s 60/min, M 10/s 150/min, L 75/s 700/min, XL 350/s 3,500/min. | V | https://developers.klaviyo.com/en/docs/rate_limits_and_error_handling |
| Metric-triggered flows can send **transactional** email only after per-email Klaviyo approval (up to 24 h), paid accounts only; editing an approved email removes the status; A/B-tested emails cannot qualify; content "should not contain any marketing content"; sends during review count as marketing. | V-help | https://help.klaviyo.com/hc/en-us/articles/360003165732 ; https://help.klaviyo.com/hc/en-us/articles/26024442679835 |
| Time delays documented: minutes/hours/days/time of day/weekday. Delay-until a date held in an event property is not documented in the delay article. | V (absence) | https://help.klaviyo.com/hc/en-us/articles/115003885212 |
| Flow webhook action: HTTPS POST, JSON only, custom headers, 2xx success, exponential-backoff retries (count not stated). | V | https://developers.klaviyo.com/en/docs/how_to_add_a_webhook_action_to_a_flow |
| System Webhooks API (Clicked Email topic etc.) is limited to **Advanced KDP customers and app partners**. Signing: `Klaviyo-Signature`, `Klaviyo-Timestamp`, HMAC-SHA256; respond within 5 s. | V | https://developers.klaviyo.com/en/docs/webhooks_api_overview ; https://developers.klaviyo.com/en/docs/working_with_system_webhooks |
| **(rev 2)** Click tracking is on by default but can be turned off account-wide, **per recipient** (click-tracking consent is separate from email marketing consent) and per link (`clicktracking=off`). Links still route through Klaviyo when it is off, but **no Clicked Email event is recorded**. The page does not say whether query parameters on the destination URL are preserved, nor whether bot/scanner clicks create events (it says recorded bot clicks are classified). Last updated 2026-11-06. Consequence: the Klaviyo-click tier (T4) has a structural blind spot, and the `vc` parameter preserving through the redirect remains an experiment. | V-help / U | https://help.klaviyo.com/hc/en-us/articles/55300524901787 |
| **(rev 2)** Since October 2026 `GET /api/events` and `GET /api/events/{id}` no longer return **aggregate-only** events (all revisions). The page says Clicked Email changes: none listed. Whether Clicked Email events are affected is not stated. Filters: `metric_id`/`profile_id` support only `equals`; `datetime` supports `>=`,`>`,`<=`,`<`; `properties.<key>` supports `equals`; the response `event_properties` is "can include identifiers and extra properties" with no documented URL field. | V / U | https://developers.klaviyo.com/en/docs/changelog_ ; https://developers.klaviyo.com/en/reference/get_events |

Consequences [I]:

- Klaviyo cannot hand us a per-recipient campaign identifier in the link. The identifier in the URL must be **typed or pasted by the admin per button** (static per campaign+product), or come from UTM settings. Nothing is per recipient, so the click ledger records "someone clicked token T", not "this customer".
- Klaviyo `_kx` cannot be decoded by us. We must not plan around it. It is useful only inside Klaviyo.
- Klaviyo's own attribution (5-day, last touch) will disagree with ours. That is fine, but both must be labelled in reporting.

### 3.2 Shopify: orders, attribution fields, webhooks

| Fact | Label | Source |
|---|---|---|
| Latest stable Admin API is **2026-10** (released 2026-10-01, supported to 2027-10-16). **2027-01 is the release candidate**, available since 2026-10-01, stable on 2027-01-01. 2026-01 stops working 2027-01-16; 2026-04 and 2026-07 stop in April and July 2027; 2025-04/07/10 are listed unsupported. New version every quarter; each supported at least 12 months. Repo uses `2025-10` for storefront/admin calls (`config/shopify.php`, listed as Unsupported by Shopify) and `2026-07` for the bundle app (`config/bundles.php:29`). **Re-verified 2026-12-02.** | V | https://shopify.dev/docs/api/usage/versioning |
| Webhook HMAC: base64 HMAC-SHA256 of the raw body keyed with the app client secret, header `X-Shopify-Hmac-SHA256`, HTTPS only. Timeout: 1 s connect, 5 s total. Retries: 8 over 4 hours, after which an Admin-API-created subscription is deleted automatically. | V | https://shopify.dev/docs/apps/build/webhooks/subscribe/https |
| Dedupe on `X-Shopify-Webhook-Id`; sequence with `X-Shopify-Triggered-At` or payload `updated_at`; no ordering guarantee within or across topics; delivery "isn't always guaranteed", so run periodic reconciliation by `updated_at`. | V | https://shopify.dev/docs/apps/build/webhooks/best-practices |
| `orders/create` "occurs whenever an order is created"; `orders/paid` "occurs whenever an order is paid"; `orders/updated`, `orders/cancelled`, `orders/edited`, `refunds/create` ("independent of the movement of money") are one-line descriptions. Finer semantics (pending payment, COD, ordering between `create` and `paid`, duplicates across the two) are **not stated**. Re-checked 2026-12-02: nothing new. Consequence: the funnel ledger runs on `orders/create` (`BundleWebhookService.php:35`) and the campaign flow on `orders/paid` (`routes/webhook.php:46-56`); they are independent and must not be assumed to be ordered. | V / U | https://shopify.dev/docs/api/admin-graphql/latest/enums/WebhookSubscriptionTopic |
| `Order.customAttributes` current. Deprecated: `landingPageUrl`, `landingPageDisplayText`, `referrerUrl`, `referrerDisplayText`, `referralCode`, `customerJourney`, `channel`, `channelInformation`. Current: `customerJourneySummary`, `attribution`. | V | https://shopify.dev/docs/api/admin-graphql/latest/objects/Order |
| `Order.attribution` (`OrderAttribution`) has only `displayName`, `handle`, `icon`: a channel label, no campaign or UTM. | V | https://shopify.dev/docs/api/admin-graphql/latest/objects/OrderAttribution |
| `CustomerJourneySummary`: `firstVisit`, `lastVisit`, `moments`, `ready`; counts null while "still in the process of being attributed". `CustomerVisit` has `utmParameters`, `source`, `sourceType`, `landingPage`, `referrerUrl`. | V | https://shopify.dev/docs/api/admin-graphql/latest/objects/CustomerJourneySummary ; .../CustomerVisit |
| Only the last 60 days of orders are readable through the Order object unless `read_all_orders` is granted. | V | Order object page above |
| The `orders/paid` **sample** payload carries `note_attributes`, `landing_site`, `referring_site`, `source_name`, a top-level `line_item_groups` array (empty in the sample), `line_items[].sales_line_item_group_id` (null on a normal line, numeric on bundle lines) and `line_items[].properties` (empty arrays). Descriptions are absent. Presence of `customerJourneySummary` in webhook payloads is not documented. Whether REST/webhook `landing_site` is still reliable after the cookie removals is not stated. **Re-verified 2026-12-02** (sample read from the webhook reference). | V (fields) / U | https://shopify.dev/docs/api/webhooks/latest ; https://shopify.dev/docs/api/admin-rest/latest/resources/order |
| Shopify stopped setting `_landing_page`, `_orig_referrer`, `_tracking_consent` cookies from 2025-09-15; recommends `window.location`, `document.referrer`, Web Pixels API, or `customerJourneySummary.lastVisit`. | V | https://shopify.dev/changelog/trackingconsent-landingpage-origreferrer-cookies-will-no-longer-be-set |
| Shopify cookie policy: `cart` 91 days; `_shopify_essential` 1 year; `_shopify_analytics` 1 year; `discount_code` session. (Third-party tables say 14 days for `cart`; they conflict. Test.) | V | https://www.shopify.com/legal/cookies |
| REST Admin API is legacy since 2024-10-01. | V | https://shopify.dev/docs/api/admin-rest/latest/resources/order |
| Admin GraphQL rate limiting is a cost-based leaky bucket by plan (per-plan numbers on the page not confirmed). Storefront API: buyer traffic is not rate limited. | V / U | https://shopify.dev/docs/api/usage/limits |

### 3.3 Shopify: storefront capture, cart, checkout, pixels, accelerated checkout

| Fact | Label | Source |
|---|---|---|
| `/cart/update.js` takes `attributes` and `note`; `/cart/add.js` takes `properties`. A line property prefixed `_` is hidden at checkout but visible in admin order details. Cart attributes prefixed `__` are not exposed via Liquid or the Ajax API **[v5: so the embed cannot read a `__` stamp back, BR-12]**. `/cart/clear.js` "does not remove cart attributes or the cart note". | V | https://shopify.dev/docs/api/ajax/reference/cart |
| Page does not state that attributes set by `/cart/update.js` reach the order. It **does** state that "private properties and private cart attributes" (double-underscore `__` prefix for attributes) are "visible on the Order details page in the Shopify admin" and that private cart attributes are absent from Liquid and the Ajax API; this implies cart attributes, private or not, reach the order. The webhook mapping to `note_attributes` is still not stated in one sentence. The Checkout UI Attributes API page says cart attributes persist through checkout. **Narrowed 2026-12-02**: V that a `__` cart attribute is carried to the order (admin view); U for the exact webhook field name. | V (order carries it) / U (webhook field) | https://shopify.dev/docs/api/ajax/reference/cart ; https://shopify.dev/docs/api/checkout-ui-extensions/latest/target-apis/checkout-apis/attributes-api |
| **"Accelerated checkout buttons don't support cart attributes."** If you rely on cart attributes they "aren't suitable". The page is silent on line properties and notes. | V-help | https://help.shopify.com/en/manual/online-store/dynamic-checkout/compatibility |
| "Buy it now" (unbranded) skips the cart; accelerated buttons work only for a single variant plus quantity. | V-help | https://help.shopify.com/en/manual/online-store/themes/dynamic-checkout |
| `checkout_completed` web pixel payload includes `data.checkout.attributes` (`{key,value}[]`), `lineItems[].properties`, `lineItems[].lineComponents[].properties` for bundle components, `discountApplications`, and `checkout.order.id`. Email/phone/address need protected-customer-data scopes. | V | https://shopify.dev/docs/api/web-pixels-api/standard-events/checkout_completed |
| App pixels declare consent requirements (`analytics`, `marketing`, `preferences`, `sale_of_data`) and load only with visitor permission. | V | https://shopify.dev/docs/api/web-pixels-api/pixel-privacy |
| That web pixels cannot write to the cart/DOM: stated in the earlier note, I could not re-open a page stating it. | U | (earlier note) |
| App embed blocks target head/body, are injected on every page the merchant enables them for, must be enabled in theme settings, and are **not active after a theme switch**. | V | https://shopify.dev/docs/apps/build/online-store/theme-app-extensions/configuration |
| App proxy signature: remove `signature`, sort `key=value` strings, concatenate without separator, hex HMAC-SHA256 with app secret, constant-time compare; separately check `logged_in_customer_id`. `Set-Cookie` and `Cookie` headers are stripped on proxied responses. Timeout/caching not stated. | V / U | https://shopify.dev/docs/apps/build/online-store/app-proxies/authenticate-app-proxies ; .../app-proxies |
| Storefront `Cart.attributes`, `cartAttributesUpdate` (max 250 values), `cartCreate` accepts attributes and discount codes and returns `checkoutUrl`. Cart expiry **[v5: the Storefront cart guide states carts expire 30 days after last update, [V] audit 2]**. | V / U | https://shopify.dev/docs/api/storefront/latest/objects/Cart |
| Discount links: the code is saved to the cart and the browser, `?redirect=` chooses landing path, removal by customer or clearing cookies. | V-help | https://help.shopify.com/en/manual/discounts/managing-discount-codes |
| Checkout UI extensions on information/shipping/payment steps are Plus-only. `applyAttributeChange` is marked deprecated ("use cart metafields"), unavailable with Apple Pay/Google Pay. | V | https://shopify.dev/docs/api/checkout-ui-extensions ; Attributes API page |
| Safari ITP deletes script-writable storage (cookies, localStorage, IndexedDB, SessionStorage) after 7 days without user interaction, and caps JS-written cookies set on a landing page to 24 hours when link decoration is detected. | V | https://webkit.org/tracking-prevention/ |

### 3.4 Shopify: bundles, Functions, fulfilment and delivery

| Fact | Label | Source |
|---|---|---|
| Order lines return bundle components "with a reference to the bundle parent". `LineItem.lineItemGroup` -> `LineItemGroup { id, title, productId, variantId, variantSku, quantity, customAttributes }` (product/variant/SKU optional; no `parentLineItemId`). `LineItem` has no `bundledComponents`. The developer bundles page does **not** say whether a parent line is present on orders. Re-verified 2026-12-02. | V | https://shopify.dev/docs/apps/build/product-merchandising/bundles ; https://shopify.dev/docs/api/admin-graphql/latest/objects/LineItemGroup |
| Since API 2025-01 the orders webhook carries `sales_line_item_group_id` on bundle lines (changelog says only that; it does not mention `line_item_groups` or topics). **Staff statements on the community forum (2025-12, 2026-08, 2026-09): a child line's `sales_line_item_group_id` matches a top-level `line_item_groups[].id` (usable from `orders/create` on API 2025-10 and later); the group's `parent_line_item_id` points at the parent line and is `null` for native bundles, "which have no parent order line"; GraphQL `LineItemGroup` has no `parentLineItemId` (gap logged, no timeline).** Treat as strong [LEAD], not documentation. Design consequence: for a native bundle the order has component lines only; the parent product is recoverable via the group (`line_item_groups[]` fields unconfirmed, else GraphQL `lineItemGroup.productId`). | V (field) / LEAD (staff, parent absent) | https://shopify.dev/changelog/posts/update-in-orders-webhook-to-view-bundles-and-their-components ; https://community.shopify.dev/t/nested-cart-lines-how-to-receive-parentrelationship-via-webhooks/26738 ; https://community.shopify.dev/t/lineitemgroup-in-order-webhooks/21138 |
| Native Bundles app: free, all plans, fixed bundles and multipacks; no mix-and-match; "SKUs are listed for individual items in orders, not for the bundle SKU"; bundle discounts apply to the parent then allocate to components by weight; no selling plans. The page does not address partial fulfilment, refunds or cancellation of components, or line properties. | V-help | https://help.shopify.com/en/manual/products/bundles/shopify-bundles ; .../eligibility-and-considerations |
| **Line-property propagation parent -> components is unstable and undocumented.** Cart Transform `lineExpand` has no operation-level attributes; attributes go on each `expandedCartItems` entry (V). `linesMerge` has operation-level `attributes` (effect not explained). Community history: 2025-05 "no way to preserve properties through the split" (Bundles app); 2025-06-16 Shopify copied parent properties to all children for all merchants, then reverted it the same day (staff statement); 2026-02-20 to 02-23 several developers report it "happening again", unexplained, no changelog. A separate thread reports properties dropped after `lineExpand`. **Conclusion: never use a parent line property as a carrier; do not depend on either behaviour.** `lineUpdate` is dev-store/Plus only. Cart Transform page version: 2026-10. | V (API shape) / LEAD (behaviour) | https://shopify.dev/docs/api/functions/latest/cart-transform ; https://community.shopify.dev/t/bundle-line-item-properties-now-propagating-to-children-causing-merchant-issues/17348 ; https://community.shopify.dev/t/line-item-properties-lost-after-bundle-split-in-checkout-shopify-bundles-app/14723 ; https://community.shopify.dev/t/line-item-properties-missing-following-cart-transform-expand-operation/303 |
| Public apps with Functions work on any plan; "Only stores on a Shopify Plus plan can use custom apps" containing Function APIs. | V | https://shopify.dev/docs/apps/build/functions |
| `FulfillmentEventStatus` includes `DELIVERED`. `fulfillmentEventCreate` exists (scope `write_fulfillments`). `Fulfillment` has `deliveredAt`. Topics: `FULFILLMENTS_CREATE/UPDATE`, `FULFILLMENT_EVENTS_CREATE/DELETE`. | V | https://shopify.dev/docs/api/admin-graphql/latest/enums/FulfillmentEventStatus ; .../mutations/fulfillmentEventCreate ; .../enums/WebhookSubscriptionTopic |
| Shopify sends shipment updates from the tracking number. Without tracking the order "remains in the On its way status" and can be marked delivered manually. Behaviour for digital/no-tracking fulfilments beyond that is not documented. | V-help / U | https://help.shopify.com/en/manual/fulfillment/setup/order-status-page/order-tracking |
| `fulfillmentCreate`: `notifyCustomer` defaults false; tracking optional; omit line items to fulfil all. | V | https://shopify.dev/docs/api/admin-graphql/latest/mutations/fulfillmentCreate |
| Shopify Flow has triggers "Order fulfilled", "Fulfillment created", "Fulfillment event created". There is **no "delivered" trigger**. | V-help | https://help.shopify.com/en/manual/shopify-flow/reference/triggers |
| **(rev 2)** Variant fixed bundles: up to 30 components; "After an app assigns components, only that app can manage them"; nested bundles are not supported; `requiresComponents` is true when a variant has components. The page does not say whether Shopify expands the bundle natively at checkout or a Cart Transform function is required, nor how the bundle appears on orders. | V / U | https://shopify.dev/docs/apps/build/product-merchandising/bundles/add-variant-fixed-bundle |
| **(rev 2)** Fulfilment of individual component lines: `fulfillmentCreate` can fulfil a subset of a fulfillment order's line items (`lineItemsByFulfillmentOrder`); nothing in Shopify's docs addresses bundle component lines specifically. The existing job fulfils by line item id (`MarkCampaignOrderFulfilledJob.php:62`) so component lines should behave like any line. | V (subset) / U (components) | https://shopify.dev/docs/api/admin-graphql/latest/mutations/fulfillmentCreate |

### 3.5 Privacy (UK, via ICO) [partly LEAD]

- A message with any direct-marketing element is treated as direct marketing in full, even if that is not its main purpose; general branding does not count; actively promoting an offer or upgrade does [V-help, from a search-result summary]: https://ico.org.uk/for-organisations/direct-marketing-and-privacy-and-electronic-communications/guidance-on-direct-marketing-using-electronic-mail/key-concepts-for-direct-marketing-using-electronic-mail/
- Whether a first-party cookie/localStorage entry holding a campaign parameter needs consent: ICO's storage-and-access guidance has "strictly necessary" and "statistical" exceptions [V: https://ico.org.uk/for-organisations/direct-marketing-and-privacy-and-electronic-communications/guidance-on-the-use-of-storage-and-access-technologies/]. Commentary says the statistical exception is narrow and excludes advertising measurement and attribution [LEAD: https://marketinglaw.osborneclarke.com/advertising-regulation/new-exceptions-explained-in-ico-final-guidance-on-storage-and-access-technologies-could-online-advertising-be-next/]. **My reading [I]: assume consent is required** for any browser-side storage of the campaign token, and design so that a declined-consent session still works through the server-side tiers (Klaviyo-click lookup, admin repair). This needs a legal decision (Q6), not an engineer's.

### 3.6 Shopify limits that matter for N lines (rev 4, checked 2026-12-02)

| Fact | Label | Source |
|---|---|---|
| Storefront `cartLinesAdd`: "You can add up to 250 lines in a single request." The page does not state a maximum number of cart lines or a per-line attribute limit. | V (250) / U (cart cap) | https://shopify.dev/docs/api/storefront/latest/mutations/cartLinesAdd |
| The Ajax Cart reference states **no** limit on cart lines, number or size of line properties, cart attributes or note length. It states that repeated failed add attempts to one cart are throttled with `429`. | V (absence) | https://shopify.dev/docs/api/ajax/reference/cart |
| A fixed cap of about 500 cart lines is reported ("cart can't contain more than 500 items", "500+ line items wipes cart"), and one app vendor says the practical limit depends on total cart data, not the line count. No primary source stated a number in rev 4. **[v5: the Storefront API cart guide states a maximum of 500 line items and 30-day expiry after last update, https://shopify.dev/docs/storefronts/headless/building-with-the-storefront-api/cart]** | V (500; rev 4 had LEAD) | https://community.shopify.dev/t/500-line-items-wipes-cart/36536 ; https://community.shopify.com/t/getting-an-error-cart-error-your-cart-cant-contain-more-than-500-items/117425 |
| Cart Transform `lineExpand`: error "Exceeded the maximum number of supported expanded cart items (150)", i.e. at most **150 expanded items per line**; expanded item and merged line quantity max **2000**. No documented cap on operations, input size or total cart lines in the part read. `linesMerge` references a merged-item limit without a number. | V | https://shopify.dev/docs/api/functions/latest/cart-transform |
| Shopify "strongly recommends Rust" so a Function does not fail "with large carts". No numeric limit was found on the Functions overview. **[v5: closed in audit 2 from the input-output page: compiled module 256 KiB; for carts up to 200 lines 11 million instructions, 128 kB input, 40 kB output (scaling with line count); input query at most 3,000 bytes; list arguments capped at 100; metafield values over 10,000 bytes are not returned, https://shopify.dev/docs/apps/build/functions/input-output]** | V (advice and limits) | https://shopify.dev/docs/apps/build/functions |
| Native Shopify bundles: "Bundles can't contain other bundles"; in orders the included items appear as individual line items and are handled separately in split fulfilments and returns; bundles cannot be exchanged. The help page states no component cap (the developer page states 30 for variant fixed bundles, rev 2). | V-help | https://help.shopify.com/en/manual/products/bundles/eligibility-and-considerations ; https://shopify.dev/docs/apps/build/product-merchandising/bundles/add-variant-fixed-bundle |
| `json` metafield value limit **128 KB**; apps that used JSON fields before 2026-04-01, or with an approved exception, can store more (up to 2,000,000 characters, 2 MB global limit). `metafieldsSet` takes 25 metafields per request. **[v5: this is the storage limit. A Function does not receive a metafield value over 10,000 bytes [V], which is the binding limit for the funnel config, BR-71.]** | V | https://shopify.dev/docs/apps/build/metafields/metafield-limits |
| Maximum number of active automatic discounts per store: not stated on the discounts developer page or the Help Centre discount-types page (read for it). | U | https://shopify.dev/docs/apps/build/discounts ; https://help.shopify.com/en/manual/discounts/discount-types |
| Size limit of an order webhook payload with many component lines or `line_item_groups`: not found. Webhook timeout 5 s and 8 retries (rev 2) are independent of N because the inbox stores first. | U | (no page states it) |
| Order edit mutations enforce a maximum number of active line items (error "The number of line items exceeds the limit of {limit}"); the number is not given in the result read. | U (search summary only) | https://shopify.dev/changelog/order-editing-new-validations-and-handled-usererrors |
| Whether `orders/paid` is delayed or ordered relative to `orders/create` for orders with many lines: not stated (unchanged from 3.2). | U | 3.2 |

Consequence [I]: nothing found in primary sources constrains our delivery design below about 30 products (bundle component cap) and our funnel cap of 20. Limits that can actually bite are our own (metafield size, discount group count) and unknown ones (cart line cap, Function instruction budget), which section 10 tests at the boundary. **[v5: the 500-line cart cap and the Function limits are now [V]; the binding funnel limit is the 10,000-byte Function config (BR-71); remaining unknowns are listed in V5-4.2.]**

---

## 4. Requirements restated and open questions

### 4.1 Restated

| ID | Requirement |
|---|---|
| R1 | Klaviyo email links land on the product details page. No checkout-redirect URL. |
| R2 | Funnel (PDP companion offers) and bundles are sold on the PDP. Anything bought from the PDP, in any combination, must still trigger the post-purchase flow **per product**. |
| R3 | The middleware must know which campaign an order came from. |
| R4 | After purchase, **every VIP product bought gets its own email**. The variant is chosen per (campaign, product) with a default fallback; no VIP product is ever left undelivered because of a missing link. |
| R5 | Existing production behaviour (Reading flow, scheduling, delivery proof, admin repair) must not regress (ADR 0001, project memory rule: do not break existing functionality). |
| R6 | A bundle or funnel never decides whether an email is sent. VIP-product membership decides; the campaign link decides only the variant. |
| R7 | Mixed carts: two VIP products give two emails; one VIP plus one non-VIP gives one email and the other item is fulfilled normally; no VIP product gives no delivery but the order is still attributed for reporting. |
| R8 | Funnels, bundles and campaign links can be created, edited, disabled or expired at any time without any order going undelivered; admins are warned before an unintended variant would be sent. |
| R9 | A missing template never fails an order: the delivery is held in an admin queue and released automatically when a template exists. |
| R10 | **(rev 3)** Products in a funnel or bundle may be VIP readings, normal readings or anything else, now or later. New checks, guardrails and hard blocks apply only to VIP campaign-flow products (`is_vip` and no automation-enabled `EmailReadingProduct` row). Other products are never blocked, and funnels or bundles containing them are never warned about. |
| R11 | **(rev 4)** A funnel or bundle holds **N products, any number** (today up to 20 in a funnel and 30 in a bundle, 2.8). Every rule is a per-product predicate or an aggregate over the set of lines; no rule, message, table, key or state may assume a pair. Any mix of classes is allowed in one order (campaign-linked to the same or different campaigns, VIP unlinked, non-VIP, Reading-flow). One unit's state never blocks another unit, and the order-level status is derived from the units (5.9). |

### 4.2 Open questions for Scott / stakeholders

| # | Question | Why it matters |
|---|---|---|
| Q1 | **(CLOSED in rev 3, was blocking)** Which flow serves a product such as P2 "Message From Spirit Reading": the personalised **Reading flow** or an **unlisted VIP product** in the Campaign flow? | **Resolved by the owner's scoping rule (5.2.2, 5.2.10):** it does not need to be known in advance. P2 can be either, now or later. A product with `is_vip` and no automation-enabled `EmailReadingProduct` row is a VIP campaign-flow product and gets the guardrails; every other product is left to its own flow and never blocked or warned about. Routing is decided per order at order time. **Residual:** which status VIP products have (UNLISTED vs ACTIVE) and whether P1 itself is a Shopify-native bundle (experiment E-2). **[v5: the status question is not non-blocking: BR-29 requires the registry to cover any status whatever the answer, so the answer only shows whether the gap bites today.]** |
| Q2 | Shopify plan: Plus or not? | Custom-app Functions (the funnel Discount Function) need Plus [V]; native discount mode is the fallback. Also gates checkout UI extensions. |
| Q3 | What does "on delivery" mean for these products? Digital email reading delivered by us (current), or physical goods delivered by a carrier? | Current system sends after a schedule, not a carrier event. If physical, carrier-driven delivery events are weak (carrier-dependent). |
| Q4 | Should the campaign email also be sent when a customer buys a VIP product **without** coming through a campaign link? | **Answered in rev 2: yes.** The product default body is sent; the order is `unattributed`, not failed (5.2). |
| Q5 | Is a campaign-specific price or bundle price required (discount tied to campaign), or is the PDP offer generally available? | Discount-by-campaign needs a code/automatic discount reading the same token. Independent of attribution but shares it. |
| Q6 | Consent position for storing the campaign token in the browser and for the delivery email's content (UK PECR). | Drives whether capture runs only after consent and whether the delivery email must be free of promotion. |
| Q7 | Does the delivery email contain upsell or promotion? | If yes, treat it as marketing (consent or soft opt-in). Also rules out Klaviyo transactional status. |
| Q8 | Acceptable unattributed rate and TTL? Should a later click on campaign B override an earlier click on A for the same product? | Policy knobs in section 5.1. |
| Q9 | May the legacy straight-to-checkout link stay available for single-product campaigns? | Cutover plan (section 8.1). |
| Q10 | **(replaced)** For a native bundle whose **parent** is itself a VIP product (P1 = "ALL 4"): one email for the parent, or one per VIP component? | **[v5: BR-41 reverses this: default `components`, parent only by per-bundle opt-in.]** Rev 2-4: 5.2.3 default was parent-only with a per-parent switch. Component emails are the alternative. A Funnel never changes this: Funnel lines are always one email each. |
| Q11 | Who owns the theme and the capture code, and is a theme app extension acceptable? | Delivery responsibility (this repo has no storefront code). |
| Q12 | Do customers ever check out through Shop Pay/Apple Pay/Buy it now on these PDPs, and is hiding those buttons on campaign sessions acceptable? | Section 5.1 / 3.3. |
| Q13 | **(ANSWERED in rev 3)** Where does the product default body live today? | **Nowhere.** No product-level reading text exists (2.7 #14, 5.2.4); the Reading flow's per-customer `ai_response` cannot be reused. The storage question is settled in 5.2.4 (Evergreen pairing, recommended); the authoring question moves to Q19. |
| Q14 | If an admin links P2 to C1 **after** P2's customers already received the default email, should they get a second email with the campaign body? | Default: no. Sent stays sent; optional manual "resend with campaign body" action. |
| Q15 | Quantity greater than 1 of the same VIP product (gifting): one email or one per unit? | **[v5: BR-37]** Default is now one email per product whatever the quantity (rev 1-4 said one per line, which is today's behaviour); needs a client yes. |
| Q16 | Is a customer who clicked while the campaign was live and buys after it was paused still attributed? | Default yes within the TTL; optional hard `ends_at`. |
| Q17 | Which admins receive the "needs template" and coverage findings, and is an in-app queue enough (no email/pager)? | 5.6.4. |
| Q18 | May the registry sync be widened to every `vip`-tagged product regardless of status, and shortened from hourly? | 5.8 #1. **[v5: BR-29 makes this a requirement, not a question: the registry covers any status with a freshness recheck.]** |
| Q19 | **(new, rev 3, blocks phases 4-5 content)** **Who authors the default body for each existing VIP campaign-flow product**, in whose voice, by when, and is "AI draft through the existing generate flow, then reviewed by Scott" acceptable? (Rev 5: the generic fallback step is removed, BR-43, so that part of the question is closed; the authoring owner is BLOCKING-OPEN, BR-51.) | Nothing exists today, so every existing VIP product starts as MISSING. Defaults on every VIP campaign-flow product are the launch gate (5.8 #5, 8.1 step 4); without them the held queue becomes the normal path. This is content work, not engineering. |
| Q20 | **(new, rev 3)** Enable the optional auto-link of companion products (5.2.4, "Optional: auto-link")? | Off by default; trades convenience for less visible per-campaign intent. |
| Q21 | **(new, rev 4)** When one order yields several emails, what is the minimum gap between emails to the same customer, and in what order (anchor product first, or funnel position order)? | Today all units of an order go out in the same tick (2.8 #1). Recommendation in 5.9.9: deterministic stagger, default 10 minutes between units, funnel-position order, configurable. Business and deliverability decision. |
| Q22 | **(new, rev 4)** For large N (say 5 or more), keep one email per product, or send a single digest email listing all readings? | The owner's rule is one email per product, so the default stays per product. A digest is offered only as an off-by-default threshold option (5.9.9). |
| Q23 | **(new, rev 4)** Same product on two lines of one order (two variants, or two funnels): one email or two? | **[v5: BR-38]** Recommendation: one (5.9.6). Still needs a client yes. |
| Q24 | **(new, rev 4)** Is the supported maximum N for a funnel 20 (today's cap) and for a bundle 30, and has the storefront widget and Discount Function been tested at N > 2 and at the cap? | Both live in another repo or are unverified (2.8, checks #14-#15). |
| Q25 | **(new, rev 4)** Admin alerts for several failed or held units of one order: one aggregated message per order acceptable? | Today one admin email per failed line (2.8 #2). Recommendation: one per order (5.9.9, 5.9.13). |

---

## 5. The hard problems: options and choices

### 5.1 (a) How the middleware learns the campaign when the customer lands on a PDP

Failure modes to design against: PDP -> cart -> checkout; multiple sessions and devices; delayed purchase; multiple campaigns; add-to-cart now, buy later; different product than the one clicked; Shop Pay/accelerated; blockers and ITP; Klaviyo link-tracking redirects.

**Carrier options for the identifier**

| Option | How | Pros | Cons / failure modes |
|---|---|---|---|
| A. UTM-only (Klaviyo UTM settings) | Rely on `utm_campaign`/`utm_id` that Klaviyo appends, read from Shopify journey data at order time | Zero admin work, no storefront code | Klaviyo defaults for `utm_campaign`/`utm_id` unverified [U]; Shopify journey data async, may be absent from webhook [U], deprecated landing fields; reflects session not the purchased item; 60-day read window; not a safe key. Fine for reporting. |
| B. Own param on PDP link + storefront capture + cart attribute (and line property) | Admin pastes `?vc=TOKEN`; app embed block captures it and stamps cart | Deterministic when it works; our widget already stamps `_zb_funnel` so the pattern exists; survives bundle structure (cart attribute is order-level) | Needs consent for storage [I]; Safari 7-day/24-hour caps [V]; accelerated checkout drops cart attributes [V-help]; theme drift (embed inactive after theme switch [V]) |
| C. Middleware short-link redirect (`https://go.example/c/TOKEN` -> PDP with `?vc=`) | Click lands on our server first | Server-side click record per click with timestamp, UA, hashed IP; token can be rotated or revoked; can add per-recipient param **if** Klaviyo could supply one (it cannot, section 3.1) | Extra hop in a chain that already has Klaviyo's tracking redirect; link-domain mismatch hurts deliverability [I]; new public SPOF; the cookie it could set is on the wrong domain unless the redirect host is a subdomain of the shop domain; adds little over B because the click record can be written from the PDP via the existing app proxy |
| D. Campaign discount code carried by link | `/discount/CODE?redirect=/products/handle` | Survives into the order as `discount_codes`; customer sees the benefit | One code per campaign, reusable, forwardable; discount may not be wanted; behaviour on empty cart unverified; stacking rules; admin overhead |
| E. Klaviyo-click lookup (identity-based) | At order time, query Klaviyo `Clicked Email` events for the buyer's profile within the TTL | The only tier that survives cross-device, cleared storage, Shop Pay, declined consent | Needs Klaviyo API read access; can only match on what Clicked Email exposes (`URL`, `$message`, campaign name: names unverified [U]); Clicked Email includes bot/scanner clicks [I]; buyer's order email must equal the Klaviyo profile email |

**Recommendation: B as the primary, with E as the cross-device safety net, plus A for reporting.** Skip C unless a per-recipient identifier becomes available. Add D only if Scott wants campaign-specific pricing (Q5).

**The token**

- Opaque, URL-safe, 8-10 chars, one per (campaign, product) pairing, stored on a new `campaign_links` row. Not the `campaign_key`. Resolved only by the middleware. No signature needed because it is an index into a table, not a self-describing claim; unknown tokens resolve to nothing.
- Why per pairing, not per campaign: the clicked product is known from the token, which gives "explicit click wins" semantics (below).

**Capture protocol (storefront, app embed block)**

```
on every page load:
  t = query param 'vc'
  if t present and t matches ^[A-Za-z0-9_-]{6,16}$ :
      visitor = existing local visitor id or new random id
      POST /apps/scott-bundles/click  {token:t, visitor, page:path, ts}      # signed app proxy
      local store (if consent): list of {token:t, ts}   # [v5: BR-03] a list, not a map keyed by product
  if local store has entries and cart lacks matching attribute :
      POST /cart/update.js  attributes: {"_vc": "<json list of {token, ts}>"}   # re-assert [v5: BR-03]
on add-to-cart by our funnel widget: add line properties _vc=<token>, _zb_funnel, _zb_group, _zb_role to EVERY line it adds,
  then call the shared stamp helper (cart attribute _vc map) and only then redirect to /cart or checkout     # 5.7 B1, B2
never set _vc on a native bundle parent line: propagation to components is unstable [LEAD], the cart attribute is the carrier there
on dynamic checkout buttons (Shop Pay / Buy it now): hide them while a campaign token is active  # Q12 [v5: not done in v1, BR-10]
```

Notes:

- The click record is written **before** any consent-gated storage so the server always has a click event, even if the browser later refuses to store. (Whether recording the click server-side without storage also needs consent is a legal question, Q6 [I].)
- **[v5: BR-03]** The cart attribute value is a JSON list of `{token, timestamp}` entries (rev 1-4: a string map `{product_id: token}`, replaced because it could not enforce the TTL and a second click overwrote the first). Max attribute count/size limits for cart attributes beyond the Storefront `cartAttributesUpdate` 250-value cap are not documented [U]; keep the map small (prune expired tokens).
- A `__`-prefixed (private) attribute would be hidden from Liquid/Ajax [V] but whether it can be written from `/cart/update.js` is unverified [U]. Use `_vc`-style visible key unless tested. **[v5: BR-12: a `__` stamp also cannot be read back with `/cart.js`, so verification is by the order or the ledger.]**

**Resolution tiers at order time (deterministic first)**

| Tier | Evidence | Confidence | Failure behaviour |
|---|---|---|---|
| T1 | Order `note_attributes["_vc"]` (cart attribute; **[v5: a list of `{token, ts}`, entries validated against the ledger and the TTL, BR-03]**) | high | If an entry resolves and is inside the TTL, bind. |
| T2 | Line property `_vc` (or legacy `_campaign_key`) on the line. Funnel lines are plain lines added by our own widget, so the property is set per line with no reliance on Shopify propagation. **Never read it from a native-bundle parent or expect it on components** [LEAD: unstable]. | high | Exact per line; legacy key keeps the old links working during cutover. |
| T2L | **(v5, BR-13)** Ledger join: clicks in the ledger matched to the order by cart token or visitor id, inside the TTL. In rev 1-4 the ledger was written but no tier read it. | medium-high | Recovers evidence when the cart attribute is lost; needs consent for the visitor id (BR-09). |
| T3 | Web-pixel `checkout_completed` echo: pixel posts `{order_id, checkout.attributes, line properties/lineComponents, visitor}` to the proxy | medium-high | Redundancy for T1 when webhook lacks attributes; consent-gated [V], so absent when declined. |
| T4 | Klaviyo Clicked Email within TTL for the order's email, matching a campaign link URL/campaign | medium | Cross-device. Marked `inferred` in the ledger; auto-apply only if exactly one candidate campaign and product is linked. |
| T4J | **(v5, BR-13)** Shopify `customerJourneySummary.lastVisit` landing page and UTMs | low-medium | Unproven [U]: `landingPage` may drop the query string; the summary can be not ready at webhook time [V]. Candidate only. |
| T5 | Admin repair (ADR 0005) with hints: landing page, UTMs from `customerJourneySummary`, discount codes, ledger clicks by visitor | n/a | Human decision. |

**Policy rules**

- **Explicit-click-wins, then linked-click, then ambient last-touch.** (rev 2, see 5.2.5.) A click on product P's token binds P to that campaign (explicit). Otherwise, among the campaigns evidenced on the order, the most recent click whose campaign has a (C, P) link picks the variant (linked). Otherwise the most recent evidenced campaign is recorded as ambient attribution for reporting and P uses its default body. Evidence is frozen at order time; the choice among frozen evidence is made at send time.
- **TTL** default 14 days from click (config), shorter than a typical business wish of 30 because Safari erases script storage after 7 idle days [V] and the server-side tiers decay with Klaviyo's 5-day window [V-help]. This is a knob (Q8).
- **Never invent a campaign, and never borrow a body from a campaign with no evidence.** (rev 2; replaces "never guess across campaigns".) Because eligibility no longer depends on attribution, a tie between two evidenced campaigns that both link P only affects *which of two valid bodies* is sent. It is resolved by recency, recorded as `resolved_by_recency` in the evidence, and never holds a delivery. A body from a campaign with no evidence on the order is never used.
- **Different product than clicked.** (rev 2) Attribution is order-level evidence; eligibility is per product; the template variant is chosen per unit from the frozen evidence (5.2.5). A customer who clicks Product A in Campaign C and buys A plus B gets an email for A (C's A body) and an email for B (C's B body if linked, else B's default, still attributed to C). Nothing is withheld because B is not linked.

**Shop Pay / accelerated checkout.** Cart attributes are not supported [V-help]. Options: (1) hide accelerated buttons on attributed sessions (rev 1-4 recommended default; **[v5: reversed, BR-10: v1 does not hide them]**; costs some conversion, Q12), (2) rely on T3/T4 for those orders, (3) accept loss. Line-property behaviour with accelerated buttons is undocumented [U]; test.

**Klaviyo link-tracking redirect.** Klaviyo wraps links through its tracking domain and appends UTMs [V-help]. Our `vc` query param must be part of the destination URL entered in the button; this is standard and survives the redirect [I]; verify in a real send that the param is preserved and not duplicated.

### 5.2 (b) Delivery units, bundle semantics and template resolution (rewritten in revision 2)

**The rule.** An email is owed for every **VIP product the customer bought**. "VIP product" is a fact about the product (the VIP registry), not about the campaign, the funnel or the bundle. The campaign link answers a different question: *which body does this product's email use?* Attribution is evidence about the order; it is never a precondition for delivery.

Three questions, three independent answers (this separation is the whole fix):

| Question | Decided by | Depends on campaign link? | Depends on funnel/bundle? |
|---|---|---|---|
| Is an email owed for this line? | VIP registry (5.2.2) and unit derivation (5.2.3) | no | no (a VIP native parent can cover its own components, 5.2.3) |
| Which campaign is it attributed to? | Frozen order evidence (5.2.5) | n/a | no |
| Which body is sent? | Template chain at send time (5.2.4) | only to pick the variant | no |

#### 5.2.1 Terms

- **VIP registry**: products in `unlisted_products` with `is_vip = true`, minus products routed to the Reading flow (5.2.2). [Code: `UnlistedProduct`, `CampaignOrderPaidHandler.php:85-97`.]
- **VIP campaign-flow product** (rev 3): a product with `is_vip = true` **and** no automation-enabled `EmailReadingProduct` row (`EmailReadingProduct::active()->automationEnabled()`, `CampaignOrderPaidHandler.php:91-96`). This is the **only** class the guardrails, coverage report, blocks and warnings apply to (5.2.10).
- **Delivery unit**: the thing that gets one email. Either a *line unit* (one order line whose product is in the registry) or a *bundle-parent unit* (one native-bundle group whose parent product is in the registry, 5.2.3).
- **Unit key**: `line:{shopify_line_item_id}` or `group:{sales_line_item_group_id}`. **(rev 4) Superseded for plain units by `product:{product_id}` (5.9.6, [v5] BR-36)**: one unit per product per order, with all lines of that product as members, so the same product on two lines is one email. `line:{id}` remains only for legacy rows and when `delivery.dedupe_same_product` is off. Everywhere below "line unit" means a plain product unit.
- **Evidence**: the set of campaign clicks found for the order (5.2.5). Frozen at order time.
- **Template source**: `campaign_specific`, `product_default`, `generic_default` (**[v5: `generic_default` removed, BR-43]**), recorded on the delivery when the template is claimed.

#### 5.2.2 Routing: which flow serves a product

A line is routed by product, once, by the same registry data both flows already use. Precedence is top to bottom.

**Scoping rule (rev 3, owner decision).** P1 and P2 in a funnel or bundle can be a VIP reading, a normal reading or any other product, now or in future. `is_vip` alone does **not** separate the flows: `ReadingOrderPaidHandler.php:214-222` also filters `is_vip` (`:217`) when it decides which Reading Products the Campaign flow claims. The discriminator is the **automation-enabled `EmailReadingProduct` row** (existing R-FLOW-ISOLATION; `CampaignOrderPaidHandler.php:91-96`, `:140-146`). The last column below states where new checks apply.

| Class | Condition | Served by | Campaign module action | New guardrails / blocks apply? |
|---|---|---|---|---|
| Reading-flow product (normal reading) | active `email_reading_products` row with `is_automation_enabled`, **not** vip-tagged | Email Reading Automation (`ReadingOrderPaidHandler.php`, personalised, untouched, ADR 0001) | Ignored, recorded as `reading_flow` in the order audit. A funnel pairing P1 (campaign) with a Reading-flow P2 is **not** a gap: the Reading flow already delivers P2. [I] The funnel widget does not collect the Reading flow's answers; the checkout-questions extension must (see `docs/development plans/Email-Reading-Checkout-Extension-Automation.md`). | **No.** Never blocked; funnels/bundles containing it never warned about. |
| Ambiguous | vip-tagged **and** automation-enabled Reading Product | Neither (both handlers refuse it, `CampaignOrderPaidHandler.php:140-141`, `ReadingOrderPaidHandler.php:81` and `:214-222`) | **[v5: BR-28: held, one work item and one alert per order, not `failed` per line]** Rev 2-4: refused as today: held `failed`-with-notification, because it is a configuration error and a paid order is stranded. Pre-existing behaviour, not a new check. New: an admin who tries to **link** it to a campaign is blocked at link time (5.6.3 #2); the audit raises an `ambiguous_registration` finding only for such a product that is linked to a campaign, never because it appears in a funnel or bundle. [I] | Only at the link action of that specific product; never funnel-side. |
| **VIP campaign-flow product** | `unlisted_products.is_vip` and not the above | Campaign flow | Unit per 5.2.3 | **Yes** (the only class). |
| Other | anything else (normal products, non-VIP, future product types) | its own flow, or none | `skipped_non_vip` in the audit, no delivery row. Fulfilled normally by the warehouse. | **No.** Never blocked; funnels/bundles containing it never warned about. |

Registry freshness (5.8 #1): classification runs at `orders/paid` time. A product id **absent** from `unlisted_products` is looked up live once (GraphQL `product(id){tags status}`) and the result persisted, so a product tagged or created within the last hour is not misclassified. A late-classification sweep (5.6.6) catches only lines whose live lookup could not complete (rev 3: it never reclassifies a line that was classified successfully; see 5.2.10). **[v5: BR-29 widens this: the registry covers any product status, and the live lookup also runs for stale rows (older than 60 minutes) and for a cached false flag when the line carries campaign evidence or a funnel property.]**

#### 5.2.3 Unit derivation (plain, Funnel, native component, native parent)

Each line is classified from the webhook payload; the line's own `product_id` is what is looked up. `_zb_funnel` and `_vc` properties are never inputs to eligibility.

| Line kind | How recognised | Unit | Notes |
|---|---|---|---|
| Plain line | `sales_line_item_group_id` null | line unit if product is VIP | Includes every **Funnel** line: the widget adds ordinary variants, so P1 and P2 are two plain lines and get two units. |
| Funnel line | plain line with `_zb_funnel` | same as plain | The funnel is irrelevant to delivery. It only appears in `funnel_orders`. |
| Native-bundle component | `sales_line_item_group_id` set; parent product resolved through `line_item_groups[]` or GraphQL `lineItemGroup { id productId }` | depends on the parent, below | There is **no parent order line** for native bundles [LEAD, staff]; the group is the only trace of the parent. |

Native-bundle decision rule, keyed on the registry (this answers "does each component need its own email?"):

| Parent product (from the group) | Component product | Result |
|---|---|---|
| In registry, switch `bundle_delivery_mode = parent` (**opt-in only, [v5: BR-41]**) | VIP | **One bundle-parent unit** for the group (`group:{id}`, product = parent). Each VIP component line is recorded as `covered` (visible, reversible), member of the parent unit. No separate component email. |
| In registry, switch `bundle_delivery_mode = parent` | not VIP (e.g. "Surprise Gift") | Never a unit. Stays open for the warehouse. It is a *passenger* of the parent unit and is **not** fulfilled by the middleware. |
| In registry, switch `components` (**default, [v5: BR-41]**) | VIP | One product unit per VIP component product. No email for the parent. |
| In registry, switch `components` | not VIP | `skipped_non_vip`. |
| **Not** in registry | VIP | One line unit per VIP component. |
| **Not** in registry | not VIP | `skipped_non_vip`. |
| Parent cannot be resolved (payload lacks it, GraphQL fails) | any | Group held in `pending_resolution` and retried (transient). After the retry budget the group falls back to `components` handling and an admin finding is raised. Never silently ignored. |

**[v5: superseded by BR-41: the default is `components` because the owner's rule is one email per VIP product, never per bundle; this rationale applies only to the per-bundle opt-in.]** Why parent-by-default [I]: P1 is the product the admin linked and wrote a body for; if P1 is a native bundle that body describes the whole offer, and sending three more bodies for the same purchase would be noise. Why this is **not** the rejected R-PARENT-WINS: nothing is suppressed because of a campaign link or because "it is a bundle". A component is covered only when its *parent is itself a VIP product* in the registry, the covered lines stay visible in the admin as `covered`, and flipping the switch to `components` releases them. The switch exists because the opposite business meaning (parent is only a container, each reading has its own body) is equally plausible.

Worked examples, P1 "Black Friday Big Bundle" (VIP, linked to C1):

| P1 is... | Order shape | Units | Gift (Surprise Gift, non-VIP) |
|---|---|---|---|
| A plain product (marketing "bundle"), P2 added by the Funnel | Two plain lines | P1 line unit, P2 line unit | not part of the order |
| A native bundle of Selfie Reading, Spirit Message, 2027 First Look, Surprise Gift, mode `parent` | 4 component lines with one group id, no P1 line | 1 bundle-parent unit (P1); 3 `covered` | warehouse fulfils it; middleware does not |
| Same, mode `components` | same | 3 line units (each VIP component, bodies by the chain) | warehouse |
| Same as native, **plus** P2 added by the Funnel | 4 component lines + 1 plain P2 line | parent unit P1 + line unit P2 | warehouse |

Idempotency key (**[v5: BR-36: for plain units the key is `product:{product_id}`, not `line:{id}`]**): **unique `(shopify_order_id, unit_key)`** on `campaign_deliveries` (the existing unique on `shopify_line_item_id` is relaxed to nullable because a parent unit has no line id; `shopify_product_id` is stored on the row). Derivation uses `firstOrCreate` on that key, so a replayed webhook, a retried job or the late-classification sweep cannot create a second delivery, and the first classification of a unit is never silently rewritten.

Quantity greater than 1: one unit, one email; `quantity` is stored for the admin and for refund arithmetic (5.2.8). Q15. **[v5: BR-37]**

#### 5.2.4 Template resolution chain (send-time)

| Step | Source | Lives in | `template_source` |
|---|---|---|---|
| 1 | Campaign-specific body for (C, product), where C is the unit's selected campaign (5.2.5) and the response is non-empty | `campaign_products` + `campaign_product_responses` (exists) | `campaign_specific` |
| 2 | The product's **default body**; the delivery is still attributed to C. **(rev 3) Does not exist in code today; must be built.** | Evergreen pairing (below, to be created and authored) | `product_default` |
| 3 | **[v5: step removed, BR-43; kept here as history]** Optional generic VIP body with `{{productTitle}}` placeholders | config row (`TemplatePlaceholder` exists, `CampaignEmailMail.php:41-45`) | `generic_default` |
| 4 | None: unit becomes `pending_template`, **held**, not failed, no pager | admin "needs template" queue | n/a |

When it runs. (a) At unit creation, to give the admin early visibility (state `pending_template` immediately if nothing resolves). (b) By the dispatcher **before** it claims a due unit (`CampaignDeliveryLifecycle::dispatchDue`, `:46`). (c) Again inside the send job just before `Mail::send`, because a template can vanish between claim and send. The chosen `template_campaign_product_id`, `template_source` and `template_resolved_at` are written when the claim succeeds and are immutable once `sent`. This extends an existing property: the response text is already read live at send time (`SendCampaignEmailJob.php:78-81`); today a missing response fails the delivery (`:68-75`), which becomes "release to `pending_template`".

**Where does a product default response body live today? Nowhere (rev 3, verified across the whole codebase).** The complete inventory:

| What | Where | Is it a default body? |
|---|---|---|
| Email **frame** defaults: `header_image`, `email_content`, `email_footer` | `UnlistedProduct` (`UnlistedProduct.php:15-17`), edited in `resources/views/admin/unlisted_products/_form.blade.php:25-54` | No. The form says "suggested defaults only" (`:28-30`). They are prefilled **once** onto the campaign "Link a product" form and copied into `campaign_products`; they are not read at send time. Reverse direction too: saving a campaign product writes its non-blank frame fields back onto `unlisted_products` (`CampaignProductController::syncProductDefaults`, `:274-285`), so the latest saved campaign form becomes the next prefill. |
| Built-in default intro and footer copy | `CampaignEmailMail.php:75-98`, used when the frame field is blank | No. Frame only. |
| The reading text (response body) | `campaign_product_responses.body`, reached through `CampaignProduct::response()` (`CampaignProduct.php:40`); written by AI generation or the manual editor | **Only campaign x product.** The mail renders `$product?->response?->body` (`CampaignEmailMail.php:52`). |
| AI prompt, subject, model | columns on `campaign_products` (`prompt_template`, `formatting_contract`, `email_subject`, `model`, `max_tokens`) | Per campaign x product. |
| Normal Reading flow per-customer text | `EmailReadingProduct` (`app/Models/EmailReadingProduct.php`), `ai_response` built from the customer's answers (`EmailReadingMail.php:56`) | **No, and not reusable.** No static body; generated per customer from their answers. Not a fallback for campaign emails. |

**Today's failure path, for comparison.** A VIP product with no `campaign_products` row is ignored by the paid handler (`:75-81` pre-filter). A linked pairing with no response returns `no response generated for pairing` (`CampaignOrderPaidHandler.php:241-243`) and the delivery is created `failed` with a notification. If the response disappears after the row was created, `SendCampaignEmailJob.php:68-76` marks the send failed and notifies. Neither path recovers on its own. Under the new design both become `pending_template` (held, auto-released), and a missing body never fails an order.

**What this means for the chain.** Step 2 (product default) must be **built**: a product-level default response (body, and optionally a default `prompt_template`, `formatting_contract`, `email_subject`, `model`) on the VIP campaign-flow product, resolved at send time as the fallback when no (C, product) response exists. The held "needs template" queue stays the last resort (step 4), now reachable only when no default exists.

Where to put it:

| Option | Verdict |
|---|---|
| A. **Reserved "Evergreen" campaign** (`marketing_campaigns.kind = evergreen`, one seeded row). Its `campaign_products` rows (plus `campaign_product_responses`) are the per-product defaults, one row per VIP campaign-flow product. | **Recommended (unchanged from rev 2, now justified against the code facts).** The Mailable, preview, test-send, AI generation, manual editor and validation (`CampaignEmailMail.php`, `CampaignProductController`, ADR 0003/0004) all key on a `CampaignProduct` and its `response`, and work unchanged. Body, prompt, formatting contract, subject and model already have columns there, so the default carries all of them for free. The Evergreen row is excluded from token minting, click resolution, the campaign list and the product picker. The frame fields on the Evergreen row are seeded once from the product's existing `UnlistedProduct` frame defaults, so existing prefill work is not lost. Cost: one filtered-out pseudo-campaign, and the frame then exists in two places (the `UnlistedProduct` prefill stays "suggested defaults only"; the Evergreen row is what is applied at send time). **[v5: BR-46 settles which wins: only the row of the body being sent supplies the frame; the `UnlistedProduct` fields are never read when sending.]** |
| B. New related table `vip_product_defaults` (1:1 with `unlisted_products`: body, optional prompt/contract/subject/model) | Clean model and keeps the Shopify-synced row untouched, but duplicates the editor, preview, AI generation and test-send paths and forks the Mailable (it would need a second template source). More code, same behaviour. Choose only if Evergreen leaks into reporting too much. |
| C. Add body (and prompt) columns directly on `UnlistedProduct` | **Rejected.** `unlisted_products` is a mixed-ownership row: the Shopify-owned columns (`title`, image, `variants`, `is_vip`, soon `handle`) are rewritten on every sync (`UnlistedProductSyncService.php:67-85`) and the frame columns are only a last-saved prefill, so it is not an authoring surface for a response. The editor, AI generation and preview all key on `CampaignProduct`, so a body here would fork them as in B, with worse ownership of the data. |
| D. Reuse the product's Reading-flow response | **Rejected.** Reading responses are personalised and generated live per customer (`EmailReadingMail.php:56`), a vip-tagged product that is also a Reading Product is refused by design, and ADR 0001 forbids sharing code paths between the flows. If Scott means "copy the existing standard wording", that is an import into an Evergreen body, not a runtime link (Q19). |

**Optional: auto-link the companion's default into the campaign (off by default, Q20).** When a funnel or bundle containing a campaign-linked product P1 also contains a VIP campaign-flow companion P2 that has **no** (C, P2) row, the system could auto-create the missing `campaign_products` row for P2 under C, seeded from P2's Evergreen body.

| | |
|---|---|
| Pros | The campaign page lists P2 with a body from day one; the per-campaign copy can be edited without a manual "link and copy" step; an admin who edits P2's body for C later does not need to remember to create the row first. |
| Cons | Creates campaign data nobody asked for and hides intent ("C deliberately promotes P2" vs "P2 inherited a copy"); a **copy** freezes the default's wording, so later edits to P2's default no longer reach C (unlike the live `product_default` step); the pairing counts as "linked", which would mask the coverage report's `product_default` status and any "link P2?" warning; funnel edits could silently grow campaign scope. |
| Where it may run | **Only on the campaign side**, at the "link P1 to C" action and via a "Link companions" button in the coverage table. Never from a funnel save or activate: the bundle app only warns about campaign facts and the campaign module reads funnels, not the reverse (5.6.3 boundary rule, R-NO-JOIN). Only VIP campaign-flow companions that already have a default body are candidates (5.2.10); nothing is created for other products. |
| Default | **Off.** The live `product_default` step gives the same customer-visible result without creating rows. Enable only if Scott wants campaign-by-campaign body tweaks to be the norm. |

Held is not failed. The held queue is an in-app list (5.6.4) with a daily digest. Escalation to the existing failure notification happens only if a held unit is within a configurable window of its due date (default 24 h) or overdue, because the 3-7 day schedule gives the admin days to react. **[v5: BR-49 adds a hard 10-day SLA with daily aggregated reminders, and BR-50 requires a named queue owner.]**

#### 5.2.5 Attribution evidence and per-unit campaign selection

Evidence is stored once per order (`order_attributions`, 7.1): a list of `{campaign_id, link_id, product_hint, tier, clicked_at}` built from T1-T4 (5.1). It is **frozen**: later campaign changes do not rewrite it. The mapping from evidence to a unit's campaign is evaluated at claim time, among the frozen evidence only:

| Step | Rule | Basis recorded |
|---|---|---|
| 1 | Evidence whose `product_hint` is this unit's product (the customer clicked this product's link) | `explicit_click` |
| 2 | Else the most recent evidenced campaign that **currently** has a (C, product) link with a body | `linked_click` |
| 3 | Else the most recent evidenced campaign, for reporting only; the body is the product default | `ambient` |
| 4 | Else no campaign | `none` (unattributed) |

Consequences that matter for the owner's scenario:

- P1 linked to C1, clicked via C1's P1 token, P2 not linked: P1 = step 1 (C1 body). P2 = step 3: attributed to C1 for reporting, body = P2's product default. If the admin links P2 to C1 **before P2's email is claimed**, P2 becomes step 2 and uses C1's P2 body. Evidence did not change; the link existence did, and it is read late on purpose.
- A body from a campaign with **no evidence** on the order is never used (P3 linked only to D, only C1 clicked: P3 gets its default, never D's body).
- Campaign status gates only **new** evidence. A click made while C was active remains evidence after C is paused or completed (Q16). Template lookup ignores campaign status. A campaign that is *deleted* can no longer supply a body, so deletion with in-flight deliveries is blocked (5.6.3).

#### 5.2.6 Rules (revised)

1. **R-ATTR.** Attribution is per-order evidence. An order may be attributed with zero eligible units (reporting only) and may have eligible units with zero evidence (default bodies).
2. **R-ELIG.** A line is a delivery unit iff its product is in the VIP registry (or it is a covered component of a VIP native parent, 5.2.3). Never because of a campaign link, a funnel, or "being in a bundle".
3. **R-NO-WAIT.** A unit's state depends only on itself. There is no order-level "all lines linked" condition.
4. **R-TEMPLATE.** The 4-step chain (5.2.4) **[v5: now 3 steps, BR-43]**, evaluated at send time. No body from an un-evidenced campaign.
5. **R-ONE-EMAIL.** At most one delivery per `(order, unit_key)`. Quantity does not multiply emails. Two VIP products give two emails, whatever the funnel or bundle. **[v5: BR-36 to BR-38]**
6. **R-COVER** (replaces R-PARENT-WINS; **[v5: BR-41: `parent` mode is opt-in, the default is `components`]**). Only components of a VIP native-bundle parent in `parent` mode are covered; covered lines are visible and releasable. A Funnel never covers anything.
7. **R-REFUND / R-CANCEL.** Per unit, see 5.2.8.
8. **R-FULFIL.** Per unit, see 5.2.8. The middleware fulfils only lines it delivered; non-VIP lines are never touched.
9. **R-FLOW-ISOLATION.** Reading-flow products keep going to the Reading flow; the ambiguous registration stays refused.
10. **R-MULTI-CAMPAIGN.** Evidence may carry several campaigns; each unit selects per 5.2.5.
11. **R-NO-JOIN.** The delivery execution path (derivation, template resolution, send, fulfil, cancel) reads orders, registry, campaigns and its own tables only. It never reads `funnels`, `funnel_items`, `bundles` or `bundle_components`. The coverage report (5.6) is the only reader of those, and it is advisory. **[v5: unit order and stagger come from the order's own line order, BR-54.]**
12. **R-SCOPE (rev 3).** New checks, guardrails, warnings and hard blocks apply only to VIP campaign-flow products (`is_vip` and no automation-enabled `EmailReadingProduct` row). Normal readings and any other product are never blocked, and funnels or bundles containing them are never warned about. Routing is decided at order time and snapshotted (5.2.10).

#### 5.2.7 Per-unit state machine

Stored `campaign_deliveries.status` values: existing `pending` (this is "scheduled": `scheduled_at` set), `generated` (legacy, unused by this flow), `sending`, `sent`, `failed`, `cancelled`; **new**: `pending_template`, `pending_resolution`, `covered`.

| Requested name | Stored as | Meaning |
|---|---|---|
| `pending_template` | `pending_template` (new) | Unit exists, no template resolves: no campaign body, **no product default (step 2, to be built; none exists today)**, no generic body. Held. Released automatically. Replaces today's hard `failed` for a missing body (`CampaignOrderPaidHandler.php:241-243`, `SendCampaignEmailJob.php:68-76`). Applies only to VIP campaign-flow units. |
| `scheduled` | `pending` + `scheduled_at` | Template resolves now; waits for its due date. |
| `sent` | `sent` | Mail accepted; delivery proof stamped. Immutable. |
| `failed_transient` | not stored | Job retries and `recoverStuck` (`CampaignDeliveryLifecycle.php:409`) already model it; the row stays `sending`/`pending`. |
| `failed` | `failed` | Terminal after retries (permanent SMTP error, double stall). Admin notified, reactivate (ADR 0005 spirit). |
| `cancelled` | `cancelled` | Order cancelled or line refunded before send, or admin action. |
| `covered` | `covered` (new) | Component of a VIP parent unit; no email of its own; releasable. |
| `pending_resolution` | `pending_resolution` (new) | Native group's parent not yet resolved. Transient. |
| `skipped_non_vip`, `reading_flow` | **no row**; entry in the order audit | Classification outcomes, not deliveries. Storing a row for every non-VIP line of every store order would be noise. |

```mermaid
stateDiagram-v2
  [*] --> pending_resolution: native group, parent unresolved
  pending_resolution --> pending: parent resolved, template resolves
  pending_resolution --> pending_template: parent resolved, no template
  [*] --> pending: unit created, template resolves
  [*] --> pending_template: unit created, no template
  [*] --> covered: component of VIP parent unit
  pending_template --> pending: template becomes available (release job)
  pending --> pending_template: at due time template vanished
  pending --> sending: dispatcher claims after resolving template
  sending --> sent: mail accepted, proof stamped
  sending --> pending: job releases (template vanished or stale claim)
  sending --> failed: permanent error or second stall
  failed --> pending: admin reactivate
  pending --> cancelled: order cancel, refund, admin
  pending_template --> cancelled: order cancel, refund, admin
  covered --> pending: admin flips parent to components
  covered --> cancelled: parent unit cancelled
  sent --> [*]
```

#### 5.2.8 Refunds, cancellations, fulfilment, edits

| Event | Rule |
|---|---|
| Order cancelled | Cancel every unit in `pending`, `pending_template`, `pending_resolution`, `covered`. `CampaignDeliveryLifecycle::cancelForOrder` (`:185-198`) currently covers only `pending`/`generated`: extend. `sent` stays `sent`. |
| Refund of a line, plain line unit | Cancel that unit if unsent and the refunded quantity covers the whole line; partial quantity is recorded, not cancelled. |
| Refund of component lines, parent unit | Cancel the parent unit only when **all** covered VIP lines (or the whole group quantity) are refunded; otherwise record `partial_refund` for the admin (the other readings are still owed). Members map through `delivery_unit_lines`. |
| Refund in `components` mode | Per line, as plain. |
| Refund after `sent` | Recorded only. Nothing is unsent. |
| Fulfilment | **[v5: BR-42: all member lines of the unit; in default `components` mode there is no parent unit]** Per unit, after `sent`. Plain unit: its line (`MarkCampaignOrderFulfilledJob.php:62`). Parent unit: **only the covered VIP component lines**; non-VIP passengers (the gift) stay open for the warehouse. Whether component lines of a native bundle can be fulfilled individually through `fulfillmentCreate` is **[U]** (3.4, experiment #7). |
| Order edit adds a VIP line | Out of scope for the paid handler (bundles cannot be added on edit [V-help]); the reconcile command (7.3) derives units for plain VIP lines it finds that have none. |
| Cancel/updated arriving before paid | The guards must test the **registry**, not `campaign_products` (`CampaignOrderCancelledHandler.php:83`, `CampaignOrderUpdatedHandler.php:69`), otherwise an order with only unlinked VIP products would be missed. **[v5: BR-60: a refund or cancel before paid is recorded and applied when units are created, not retried and not lost.]** |

#### 5.2.9 Scenario table (rewritten)

| # | Scenario | Outcome |
|---|---|---|
| 1 | Funnel P1 (linked to C1) + P2 (VIP, not linked), click on C1's P1 link | Two plain lines, two units. P1: C1 body (explicit click). P2: attributed to C1 (ambient), `product_default` body, or `pending_template` if P2 has no default. No wait, no failure. |
| 2 | Same, admin links P2 to C1 before P2's email is claimed | P2 uses C1's P2 body (step 2). P1 unaffected. |
| 3 | Same, but P2 is linked only to campaign D, only C1 clicked | P2 gets its default, never D's body. |
| 4 | Funnel with P1 (C1) and P3 (D), both campaigns clicked | P1 = C1 body, P3 = D body (each explicit or linked). |
| 5 | P1 + a non-VIP plain product | One email (P1). The other item is fulfilled by the warehouse. |
| 6 | Neither product is VIP, campaign clicked | No delivery. Order still has evidence rows for reporting. |
| 7 | P1 native bundle, VIP, mode `parent`, components three VIP + gift | One parent unit, three `covered`, gift untouched. **[v5: only when the parent opt-in is on, BR-41; the default `components` gives three product units.]** |
| 8 | Same, mode `components` (**default**, BR-41) | Three line units, no email for P1 itself. |
| 9 | Native bundle whose parent is not VIP, components VIP | Each VIP component its own unit. |
| 10 | Native group whose parent cannot be resolved | `pending_resolution`, retried, then components fallback plus finding. |
| 11 | VIP product, no click evidence (organic) | `unattributed`, default body. Not a failure. |
| 12 | P1 linked to C and D, only C clicked | C. Both clicked: most recent, `resolved_by_recency`. |
| 13 | P2 is a Reading-flow product inside a funnel with P1 | Reading flow delivers P2. Campaign module ignores it (`reading_flow`). Not a gap. |
| 14 | P2 is both vip-tagged and an automation-enabled Reading Product | **[v5: BR-28]** Held with one work item and one alert per order; the Reading handler still refuses it as today (rev 2-4: refused and notified, failed per line); also a registry finding before any order. |
| 15 | P2 quantity 2 in the funnel | One email for P2. |
| 16 | Refund of P2 before send | P2 unit cancelled; P1 unchanged. |
| 17 | Order edited to add a plain VIP line | Reconcile derives a unit (`late_classified`). |
| 18 | Product removed or unpublished in Shopify after the order | Unit and template are keyed on stored ids; the email still sends. PDP link breaks; admin finding. |
| 19 | **(rev 3)** Funnel pairs campaign-linked VIP P1 with P2 that is a normal product (not VIP, or a normal reading with an automation row) | P2 is not a campaign-flow product: no unit, no check, no warning, no block, no finding; funnel save is silent about P2. P2 is served by its own flow (normal readings: `ReadingOrderPaidHandler`). P1 behaves as scenario 1. |
| 20 | **(rev 3)** Funnel or bundle where **neither** member is a VIP campaign-flow product | Coverage report and funnel wizard produce nothing for it. Order still attributed for reporting if campaign evidence exists (scenario 6). |
| 21 | **(rev 3)** P2 is VIP campaign-flow, no campaign body, **no product default** | `pending_template`, held, auto-released when a default or campaign body exists. Never `failed` (today it would fail: `CampaignOrderPaidHandler.php:241-243` / `SendCampaignEmailJob.php:68-76`). |
| 22 | **(rev 3)** P2 changes class after orders exist (normal product later gets the `vip` tag, or a VIP product is later registered in the Reading flow) | Orders already placed keep the class they were routed with; only orders placed afterwards use the new class (5.2.10). |

#### 5.2.10 Scope and class changes (rev 3)

**Scope.** The guardrail machinery (coverage report, funnel and bundle warnings, link/activate/unlink blocks and confirms, findings, held queue, audits) knows about exactly one class: the VIP campaign-flow product. A funnel or bundle can contain any mix of VIP readings, normal readings and other products, now or in future; only its VIP campaign-flow members are ever evaluated.

| Funnel / bundle members | Check performed | Output |
|---|---|---|
| **Neither** is a VIP campaign-flow product | none | nothing: no warning, no finding, no block |
| **One** is (e.g. P1 VIP campaign-flow, P2 a normal reading) | that member only: its link and template status (campaign-specific / product-default / MISSING) | findings and warnings about **that product**, never mentioning the other member; the other member is not named as a gap |
| **Both** are | full check: each member's template status and the companion-unlinked rule (5.6.3 #3-4) | WARN or CONFIRM per 5.6.3 |

The bundle app stays silent whenever fewer than one member is campaign-flow. The campaign module may BLOCK or CONFIRM only its own actions on campaign-flow products (5.6.3). The one boundary case is the ambiguous product (vip-tagged and automation-enabled): refused at order time as today and blocked at link time, never surfaced through a funnel.

**Class change after orders exist.** The class of a line is decided **at order time** from the registry and the Reading registration at that moment, and is **snapshotted** in `order_unit_plans` (7.1: per-line classification and `registry_snapshot_at`). It is never re-derived from the product's current state.

| Change | Orders placed before | Orders placed after |
|---|---|---|
| Normal product gets the `vip` tag (and has no automation row) | Keep their old class: no unit, no delivery. Not retro-delivered. | Campaign-flow: unit, template chain. Newly delivered lines show up in the shadow diff (8.1). |
| Product registered in the Reading flow (automation row added) after orders exist | Keep their class: campaign-flow units already created continue to completion and keep their template resolution; unsent units still send. | Reading flow (or ambiguous refusal if still vip-tagged). |
| `vip` tag removed | Existing units still send (I-2). | Not campaign-flow; no email. Raised as a finding only if the product has a campaign link or open units (5.6.2 viii). |

Consequence for revision 2's late-classify sweep (5.6.6): it exists for registry **lag** (product was VIP when ordered but the hourly registry had not caught up). With the snapshot rule it acts only on lines whose live lookup at order time failed or was inconclusive; it never reclassifies a line that was classified successfully, so tagging a product `vip` later cannot retro-deliver past orders. Admin repair (`campaign-emails:rederive`) remains the explicit, per-order override.

### 5.3 (c) Order to campaign attribution and conflict resolution

Mechanics (section 7 has the model). Revision 2 splits the work in two: **attribution** (evidence, per order) and **unit derivation and template selection** (per unit, 5.2).

1. On `orders/paid`, the handler (a) classifies lines and derives delivery units (5.2.2-5.2.3), (b) gathers evidence (T1, T2), (c) asks the `AttributionResolver` for the order's evidence list, (d) persists an **order attribution row** (append-only, versioned) with `tier`, `evidence`, `resolver_version`, `decided_at`, (e) creates a delivery per unit with **no dependency on the evidence**: units are created `pending` or `pending_template` whether or not evidence exists.
2. T3 and T4 are asynchronous refinements: an order with no evidence is held `unattributed` and may be upgraded within a short window. **The 3-7 day random delay is free time for late evidence** [I]: T3 (pixel echo) and T4 (Klaviyo lookup) run as deferred jobs before `scheduled_at` is claimed. Because the email is no longer blocked on evidence, late evidence only changes the template variant, and only if it arrives before the claim.
3. Evidence states: `attributed` (T1-T3), `inferred` (T4 only, below the auto threshold), `unattributed` (none), `invalid` (token unknown or inactive: kept for diagnostics, **no longer blocks delivery**), `multi` (more than one campaign evidenced; resolved per unit by 5.2.5, recorded, not held).
4. Never rewrite history: a re-resolution writes a new attribution row and supersedes the old one. Deliveries already `sent` keep the basis they were sent with.

### 5.4 (d) Delivery-triggered automated response

**Reframe.** There are three things "delivery" can mean:

| Meaning | Trigger | Current? |
|---|---|---|
| D1. Delivery of the digital product (the reading) to the customer | Scheduled by the middleware: `scheduled_at` from shipping method window | **Yes, today** |
| D2. Carrier delivery of a physical item | Shopify `FULFILLMENT_EVENTS_CREATE` with status `DELIVERED`, or Klaviyo "Delivered Shipment" | No |
| D3. Shopify "fulfilled" | `orders/fulfilled` or fulfillment webhooks | No (the middleware itself creates fulfilments) |

**Options**

| | Option 1: middleware schedules and sends (today) | Option 2: Klaviyo flow triggered by a custom event | Option 3: Shopify delivery/fulfilment event drives send |
|---|---|---|---|
| Trigger | Row `status=pending` + `scheduled_at <= now`, atomic claim | Middleware POSTs a custom event to Klaviyo; metric-triggered flow sends | `FULFILLMENT_EVENTS_CREATE` DELIVERED webhook |
| Per-campaign/product/bundle template | Already in `campaign_product_responses`, admin-editable, preview, resend | Template per product must live in Klaviyo; our HTML would need to be pushed to Klaviyo templates (1,000-template cap on the Templates API per the earlier research) or passed in the event | Same as option 1 |
| Timing control | Exact (random window + same-day expedite) | Delay-until-date from an event property not documented [V absence]; workaround is to post the event at send time | Carrier-dependent, unreliable |
| Reliability | Proven design (ADR 0023: claim token, stuck recovery, health check) | Event POST returns 202 without confirmation; dedupe needs `unique_id` [V] | Delivery events exist only for supported carriers with tracking [V-help]; digital items have no delivery event; Flow has no delivered trigger [V-help] |
| Compliance | Delivery proof + open tracking exist (ADR 0026) | Transactional status needs per-email approval, no marketing content, editing removes it [V-help] | n/a |
| Failure modes | Scheduler not running; documented and alerted | Klaviyo profile suppression, smart sending [U], flow left in draft/manual | Missing events = never sent |

**Recommendation: Option 1 stays the delivery engine for D1.** Add a thin, optional **Klaviyo mirror**: when a delivery becomes `sent`, post a custom metric "VIP Delivery Sent" with properties (campaign token, product ids, order id), `unique_id = delivery tracking_token`, so marketers can build suppression/segments/reports in Klaviyo without owning the send. Treat Option 3 as relevant only if physical VIP products exist (Q3); implement it then as a separate listener on `fulfillment_events/create` that cancels nothing and only adds a "carrier delivered" timestamp to the delivery for reporting.

Dedupe and timing rules are unchanged from the current lifecycle (the row is the source of truth, claim token). Revision 2 changes the unit key to `(order, unit_key)` and moves template selection to claim time (5.2.3-5.2.4).

### 5.5 (e) Bundles on the PDP: technical implementation

| Option | What | Pros | Cons |
|---|---|---|---|
| E1. Funnels (existing Scott Bundles offers) on the product page | Theme block shows offer, widget adds **plain lines** with `_zb_funnel`, Discount Function discounts when all items present | Already built; plain lines, so the per-product unit model of 5.2 applies directly; **our JS adds the lines, so we control the property stamp** and need no Shopify propagation; analytics exist (`funnel_orders`) | Function needs Plus if the app is a custom app [V]; native mode discounts whenever enough items are present (`config/bundles.php:54-57`); campaign discounts not tied to a campaign; funnel items are unstable rows (`FunnelService.php:399`) |
| E2. Shopify fixed bundles (legacy Bundle flow, `productVariantComponents`) | Parent product on the PDP | Native; components visible per SKU; works any plan | Orders carry component lines and a group, **no parent line** [LEAD]; property propagation unstable [LEAD]; no mix-and-match; no selling plans [V-help]; fixed-bundle expansion mechanism unconfirmed [U] |
| E3. Custom Cart Transform (expand/merge) | Function builds the bundle from cart lines | Full control, can carry attributes per expanded item [V] | Custom app Functions need Plus [V]; more code; `lineUpdate` Plus/dev only [V]; failure silently removes the transform output unless `blockOnFailure` [V] |
| E4. Third-party bundle app | Off-the-shelf | Fast | Unknown order shape; vendor lock; out of our control for property stamping |

**Recommendation: E1 for new PDP offers (it is the owner's scenario), keep E2 supported through the group-aware unit derivation of 5.2.3, defer E3/E4.** Rationale [I]: E1 puts add-to-cart in our own widget, and under the per-product rule a Funnel needs no special handling at all in the delivery path. For E2, the cart attribute (T1) is the carrier, never a line property.

### 5.6 (f) Late binding: funnels, bundles and campaign links created, edited or expired after a campaign is live

**Question.** What if a funnel or bundle is created or edited after a campaign is active and its products are linked? Answer in two layers. Layer 1 (5.6.1-5.6.2) is **safety by construction**: no late change can leave a paid VIP product undelivered or deliver the wrong customer's content. Layer 2 (5.6.3-5.6.7) is **intent**: guardrails that make sure the email sent is the one the admin meant, not merely *an* email.

#### 5.6.1 Invariants

| # | Invariant | Enforced by |
|---|---|---|
| I-1 | Delivery eligibility depends only on the VIP registry membership of the line's product (and, for native bundles, the parent's registry membership). It never reads `campaign_products`, funnels, bundles or any link. | 5.2.2-5.2.3, R-ELIG |
| I-2 | Order-time facts are snapshots: unit keys, product ids, quantities, the evidence list. Later funnel or campaign edits cannot change them. | `order_attributions`, `campaign_deliveries` columns (7.1) |
| I-3 | The template is resolved at claim time among **frozen evidence**, and is immutable once `sent`. | 5.2.4-5.2.5 |
| I-4 | "Held" is not "failed". A unit with no template waits and is released automatically; nothing is lost. | `pending_template`, release job (5.6.6) |
| I-5 | The delivery execution path never joins `funnels`, `funnel_items`, `bundles`, `bundle_components` (R-NO-JOIN). Deleting, disabling, editing or repricing a funnel has zero effect on existing deliveries. | code boundary, tested |
| I-6 | Campaign status gates only **new evidence**. Template lookup ignores status. Actions that would strand non-terminal deliveries are blocked or confirmed. | 5.6.3 |
| I-7 | Derivation is idempotent: unique `(order, unit_key)`; a stored derivation plan means sweeps and replays can only add units for lines that have none, never re-plan a group. | 7.1, 5.8 #4 |
| I-8 | Coverage findings are derived, advisory and recomputable. They never gate delivery. | 5.6.4 |
| I-9 | **(rev 3)** Scope: guardrails, findings, warnings and blocks concern only VIP campaign-flow products. A product's class is snapshotted at order time; a later class change affects only later orders. | 5.2.10, R-SCOPE, `order_unit_plans` |

#### 5.6.2 The seven scenarios, plus two the review turned up

(Rev 3: "VIP companion" in this table always means a VIP **campaign-flow** product. A companion that is a normal reading or any other product is outside the guardrails: no warning, no finding, no block; 5.2.10.)

| # | Situation | What happens (by invariants) | Guardrail (prevention) |
|---|---|---|---|
| i | **Funnel created later** pairing campaign-linked P1 with unlinked VIP P2, or with P3 linked only to campaign D | Orders produce units P1, P2 (and P3). P1 gets C1's body; P2 and P3 get their **defaults** (attributed to C1 for reporting; never D's body because D has no evidence). Nothing is undelivered. | Funnel save/activate returns a warning naming the uncovered VIP companions (B6). Campaign page shows the companion in its coverage table. Nightly audit. |
| ii | **Funnel edited** (items added/removed) while emails are out and customers are mid-journey | Widget config is republished on every sync (`FunnelSyncService.php:287-318`), so new page views see the new offer. Lines already in carts are ordinary variants and remain VIP units. A removed item simply stops being offered; whoever already bought it is delivered as before. Discount/price changes are a funnel-app concern (existing `needs_review`, `BundleWebhookService.php:110-133`), not a delivery concern. Funnel item ids change on every save (`FunnelService.php:399`), so nothing durable keys on them. | Coverage recomputed on `FunnelPublicationChanged` (B5) for the (funnel, variant) pairs added. |
| iii | **Campaign-linked product added after the funnel exists** | The click token is minted at link time, so no evidence for it can pre-exist; later orders attribute normally. | Link hook (`CampaignProductController::store`, `:60`) runs coverage for the product: finds funnels/bundles containing it, warns about VIP companions not linked, offers "link to this campaign / set campaign body / keep default". |
| iv | **Funnel deleted, disabled or repriced after a campaign send** | Existing units are unaffected (I-5). In-flight carts keep their lines; checkout may price differently if the Discount Function config changed (business risk, not delivery). `funnel_orders` keeps its rows because funnels are soft-deleted and tracking reads `withTrashed()` (`FunnelTrackingService.php:38,82`). | Coverage rows for the funnel close on recompute. Funnel disable/delete shows an info line "campaign C promotes this funnel" (B6). |
| v | **In-flight carts and orders placed before/after a change** | Cart before change, order after: units from the order's lines, evidence from the cart attribute. Order before change, email not yet claimed: template re-resolved at claim, so a new link or body **applies** (intended, I-3). Order before change, already `sent`: immutable. | The save-body screen already shows how many unsent buyers an edit reaches (`docs/domain/campaign-email-automation/CONTEXT.md`, Dispatcher); extend it with "N would switch from default to this body". |
| vi | **Funnel with products linked to two different active campaigns, click from only one** | Evidence = the clicked campaign only. Each unit selects per 5.2.5: the clicked product explicit, the other product via step 2 only if the clicked campaign links it, else its default. A body from the un-clicked campaign is never used. | Coverage flags "cross-campaign funnel" as an informational row. |
| vii | **Campaign expires or pauses while the funnel stays live** | New clicks write no evidence (token inactive). Earlier evidence still valid inside the TTL (Q16). Companions revert to defaults. Deliveries already attributed continue. | Campaign pause/complete shows "N funnels still promote products of this campaign; N pending deliveries are unaffected". INFO. |
| viii | **VIP tag removed from P2 in Shopify** after funnel and campaign were set up | New orders of P2 are classified non-VIP: **no email, silently**. Orders already derived are frozen and still send. | Registry sync detects `is_vip` true to false and raises a CRITICAL finding if P2 is referenced by an active campaign link or has open units (**[v5: BR-30]** also when P2 has a paid order in the last 30 days or sits in a live funnel; the rev 3 narrowing that dropped the funnel trigger is withdrawn because P2 was campaign-flow until the tag changed and is still being sold, now silently without an email). Not blockable (it happens in Shopify). |
| ix | **P2 deleted or archived in Shopify** | Existing units unaffected. Funnel flagged by the existing webhook path. | Same finding path; PDP link health already flagged at link-render time. |

#### 5.6.3 Decision table: hard block, confirm, or warning

Levels, and why they are defined this way:

- **BLOCK**: the action violates a registry or data-integrity invariant, or would strand paid deliveries with no safe fallback. No override.
- **CONFIRM**: customer-visible degradation is possible but a safe fallback exists (held queue, default body). Proceeds only with a typed acknowledgement that is recorded.
- **WARN**: a coverage gap with a fallback. Inline banner plus a finding in the queue. Never stops the action.
- **INFO**: no action needed.

Boundary rule: **the campaign module may BLOCK or CONFIRM its own actions; the bundle app only WARNs about campaign facts.** Blocking a funnel save because of campaign state would couple the two apps' availability, and funnels are merchandising, not delivery. The funnel wizard already separates `errors` (block) from `warnings` (allow) (`FunnelService.php:70-130`, `FunnelApiController.php:231-233`) and treats a missing SKU as a warning; coverage gaps follow the same convention.

| # | Action | Level | Reason |
|---|---|---|---|
| 1 | Link a non-VIP product to a campaign | **BLOCK** (exists) | Registry invariant: only VIP products are linkable. |
| 2 | Link a product that is also an automation-enabled Reading Product | **BLOCK** (moved from order time to link time) | Ambiguous routing (ADR 0001); the order-time refusal strands a paid order. Fires only on the link action of that specific product (the one boundary case, 5.2.10). **[v5: BR-28: the class can change after linking, so the order-time check stays authoritative and yields a held item, not a failed row.]** |
| 3 | Link P1 where a funnel/bundle companion P2 is a **VIP campaign-flow** product, not linked to this campaign, **has** a default body (status `product_default`) | **WARN** | Safe fallback; offer "link P2 and copy body" or "keep default". |
| 4 | Same, but P2 has **no** body anywhere (no campaign, no default, no generic; status `MISSING`) | **WARN** at link time, **CONFIRM** at campaign activation | Deliveries would be held, which is safe but means a paid customer waits. Blocking at link time would recreate the deadlock in the admin UI. |
| 5 | Companion is **not** a VIP campaign-flow product (non-VIP, normal reading with an automation row, any other product) | **NONE: not evaluated** (rev 3; was INFO) | Outside the guardrails (R-SCOPE). Never blocked, warned about, or listed as a finding; fulfilled or delivered by its own flow. |
| 6 | Activate a campaign whose linked product has no usable body (no campaign body, no default) | **CONFIRM** | The admin is about to drive traffic at a product that will be held. |
| 7 | Delete a campaign with non-terminal deliveries attributed to it | **BLOCK** (offer pause/archive) | Cascade deletes bodies and nulls delivery pairings (`...create_campaign_email_tables.php:38-42`, `...create_campaign_deliveries_table.php:15-18`). Integrity. |
| 8 | Unlink (C, P) with non-terminal deliveries attributed to C | **CONFIRM** if a default exists (shows how many switch); **BLOCK** if no default | Without a default the deliveries would drop to held with no body at all. |
| 9 | Pause or complete a campaign with in-flight deliveries | **INFO** | Status gates new evidence only (I-6). |
| 10 | Delete or empty a product default body while units reference `product_default` | **CONFIRM** | Units would re-resolve to generic or held. |
| 11 | Edit a body with unsent buyers | **INFO** with count (exists) | Live-body semantics already documented. |
| 12 | Funnel create/save/activate pairing a campaign-linked product with a **VIP campaign-flow** product lacking campaign body | **WARN** (in `warnings[]`) | Convention above. |
| 13 | Funnel activate where the VIP campaign-flow companion has no body anywhere (`MISSING`) | **WARN, high severity** | Fallback is the held queue; the campaign side owns the CONFIRM (row 6). |
| 14 | Funnel item removed/edited, funnel paused/deleted | **INFO** if campaign C promotes a campaign-flow product in it | Deliveries unaffected (I-5). |
| 15 | VIP tag removed in Shopify from a product with a campaign link, open units, **[v5: BR-30]** a paid order in the last 30 days or a place in a live funnel | **CRITICAL finding** (cannot be blocked) | Silent non-delivery for new orders (scenario viii). Not raised for a product with none of these. |
| 16 | **(rev 3)** Funnel or bundle whose members are none, or only non-campaign-flow products (normal readings, other products) | **NONE** | Out of scope (5.2.10). The funnel wizard and bundle push return no campaign warnings, and no finding is created. |
| 17 | **(rev 3)** Funnel with exactly one campaign-flow member | Rows 3-4, 12-13 evaluated for that member only | The other members are never named as gaps. |

#### 5.6.4 Campaign readiness and coverage report

Purpose: for each campaign, show every **VIP campaign-flow** product a campaign customer can reach and whether its email is covered. **Scope (rev 3):** only VIP campaign-flow products are evaluated. Funnel or bundle members that are normal readings or any other product get no row, no status, no severity and no finding; at most a neutral "N other products handled by their own flow" label so the admin is not confused. A funnel with no campaign-flow member does not appear in the report at all (5.2.10).

Definition. For each campaign C (status draft or active) and each linked product L:

1. **Reach(L)**: funnels F that are not deleted and (L is an offer item of F **or** L is in F's trigger products), flagged `live` when `Funnel::isLive()` (`app/Models/Funnels/Funnel.php:83`); bundles B whose components include L, whose `offerTargetProductIds()` includes L (`Bundle.php:96-110`), or where L is the parent; plus one aggregate row for "broad" funnels (trigger *all* or *cart value*; collection and tag triggers need live product-to-collection/tag data and are reported as "unevaluated" in v1).
2. **Companions** = every other product in those funnels/bundles that is a **VIP campaign-flow product** (in the registry, no automation-enabled Reading row). Every other member (non-VIP, normal reading, anything else) is skipped, not listed as a gap.
3. **Template status** for L and each companion P, in order (three user-facing statuses plus the optional generic): `campaign_specific` (a (C,P) body exists), `product_default` (an Evergreen body exists; **none exist today**, so every existing VIP campaign-flow product starts as MISSING until authored, Q19), `generic_default`, `MISSING`.
4. **Severity**: MISSING on an active campaign = high; `product_default` = medium (information only if the owner accepts defaults); `campaign_specific` = ok; routing class `ambiguous` (linked to a campaign) = high.

| Campaign | Linked | Reached via | VIP campaign-flow companion | Status | Severity | Actions |
|---|---|---|---|---|---|---|
| C1 | P1 | Funnel "BF pair" (live) | P2 | product_default | medium | Link P2 to C1 and copy body / Set campaign body / Accept default |
| C1 | P1 | Bundle "Spirit set" | P4 | MISSING | high | Write default body / Link to C1 |
| C1 | P1 | Funnel "BF pair" (live) | P5 (campaign body written) | campaign_specific | ok | none |

Not in the table by design (rev 3): a "Surprise Gift" or a normal reading P2 in the same funnel. They are not campaign-flow products (5.2.10).

Also a second view independent of campaigns: **VIP campaign-flow products with no default body (`MISSING`) that appear in any live funnel or bundle**, which is the organic-traffic risk and the real launch gate (a default on every VIP campaign-flow product removes the held queue as a normal path). Because no product default exists today, this view lists every existing VIP campaign-flow product at launch and is the work list for Q19.

Storage: derived into `campaign_coverage_findings` (7.1) so the admin sees an in-app queue (open / acknowledged / resolved with who and when) and the audit can diff runs. If the admin has no in-app inbox, this table and a navigation badge **are** the queue. Notification policy: in-app queue and a daily digest. No pager and no per-finding email. Only the overdue-held escalation (5.2.4) reuses the existing failure notification.

Dependency note: the funnel side exposes reads through a `FunnelCatalogReader` interface (B4); funnel `product_id` values are GID strings and must be normalised with `Gid::toId` before comparing with numeric campaign product ids.

#### 5.6.5 Bidirectional hooks

Use Laravel events inside the monolith. No Shopify webhooks are needed because both apps are in this repo. Prefer **one choke point per module** over controller hooks, so a future caller cannot bypass them.

| Source | Where today | Event | Listener (queue `campaign-emails`) |
|---|---|---|---|
| Campaign product created | `CampaignProductController::store` (`:46-74`, create at `:60`) | `CampaignLinkChanged` | recompute coverage for product L and its reach; mint token |
| Campaign product deleted | `CampaignProductController::destroy` (`:76-85`) | `CampaignLinkChanged` | recompute; apply decision rows 7-8 **before** deleting |
| Body created, edited, emptied | `CampaignProductController::respond` (`:159` onward) | `TemplateChanged` | recompute; **release held** units (5.6.6) |
| Campaign status/ends | `MarketingCampaignController::update` (`:79-83`), `destroy` (`:94`) | `CampaignStatusChanged` | recompute; rows 6, 7, 9 |
| VIP flag flips | `UnlistedProductSyncService::sync` (`:71`) and the `products/update` handler (B10) | `VipRegistryChanged` | recompute; scenario viii finding |
| Funnel create/update/activate/deactivate/resync | single choke point `FunnelSyncService::sync` (`:44-51`), called by `persist` (`:239`), `status` (`:151`), `resync` (`:166`) | `FunnelPublicationChanged` (carries product ids before and after) | recompute coverage for the affected products |
| Funnel delete | `FunnelSyncService::remove` (`:56-62`) via `destroy` (`:195`) | `FunnelRemoved` | close findings |
| Legacy bundle push/status | `BundleSyncService::push` (`:37`), `changeStatus` (`:60`) | `BundleOfferChanged` | recompute |
| Draft funnel saved | `FunnelService::saveDraft` (`:257`) | none | Drafts are never live (ADR 0030); warn at first publish only. |

Direction of dependency: **Campaign reads Funnel; Funnel emits events and never references campaigns.** The funnel wizard warning (B6) uses an interface owned by the funnel context and implemented by the campaign module, so the funnel context stays independent in `CONTEXT-MAP.md`. This is a new cross-context relationship and needs its own ADR (not an edit of ADR 0001).

#### 5.6.6 Scheduled audits and release of held deliveries

| Job | Cadence | Purpose |
|---|---|---|
| `campaign-emails:audit-coverage` | nightly, and after `shopify:sync-unlisted-products` | Recompute every finding from scratch, open/close, catch missed events, edits made outside the app. |
| `campaign-emails:release-held` | on `TemplateChanged`, and every 10 minutes | Re-resolve each `pending_template` unit; move to `pending` when a body resolves. If `scheduled_at` is in the past, set it to now plus a bounded random offset (0-30 min) so a large release does not burst the mailer. |
| `campaign-emails:late-classify` | every 15 minutes | Safety net for registry lag: for orders from the last 48 h in `shopify_webhook_events`, derive units for lines whose order-time live lookup was inconclusive and whose product is **now** a VIP campaign-flow product (`late_classified`). Only adds units for lines absent from the stored plan (I-7). **(rev 3)** It never reclassifies a line that was classified successfully at order time (5.2.10), so a later `vip` tag cannot retro-deliver past orders. |
| `campaign-emails:audit-held` | hourly | Escalate held units whose due date is within 24 h or past (once per unit). Health metric: count and oldest age (extend `email-automation:health`). |
| `campaign-emails:reconcile-orders` | scheduled | Pull orders by `updated_at` and feed any missing paid order into the inbox (Shopify best practice [V]). |
| Unit-less VIP audit | daily | Compare paid orders in Shopify (last 7 days) with units: any VIP-product paid line without a unit is a finding. The invariant checker for scenario viii and registry lag. |

#### 5.6.7 Orders already placed when a template is added later

- **Held units** (`pending_template`): released automatically and sent with the new body; the customer cannot tell it waited.
- **Scheduled units** resolved earlier to the product default: re-resolved at claim, so a campaign body linked in time wins. The admin sees how many units would switch before saving.
- **Sent units**: immutable. A manual "resend with campaign body" action may exist (Q14); it is never automatic, to avoid a second email.
- **Orders placed before the campaign or link existed**: no evidence, default body, unaffected.
- **Admin repair**: `campaign-emails:rederive {order}` re-runs derivation and selection for one order (adds missing units only, I-7), and the existing ADR 0005 reactivate/resend actions apply.

### 5.7 (g) Changes to the Scott Bundles app

The bundle app is the owner's own and its backend is in this repo, so we are free to change it. Findings first, then changes.

**What the code shows** (all cited above): funnel lines are plain lines the widget adds (so no Shopify propagation is involved for the owner's scenario); the widget reads one metafield (`FunnelSyncService.php:287-318`); order attribution is `_zb_funnel` on `orders/create` writing one row per (funnel, order) (`FunnelTrackingService.php:58-114`); item rows are deleted and recreated on save (`FunnelService.php:399`); product ids are GID strings; there is no event or hook mechanism and no link to campaigns; the cart-transform function in this repo is a registered no-op (`BundleSetupService.php:85-95`); the widget, theme blocks and Functions are in another repo.

**Headline: no bundle-app change is required for delivery correctness.** Under the per-product rule (5.2) a Funnel needs no special handling in the delivery path, and invariants I-1 to I-8 hold without touching it. The changes below reduce attribution loss and give the guardrails their data. Tiers: **R** required for the design's attribution robustness, **G** guardrails (recommended), **N** nice to have.

| # | Change | Tier | Where | Effort | Risk | Why |
|---|---|---|---|---|---|---|
| B1 | Widget stamps `_vc` (when a campaign token is active) on **every line it adds**, next to `_zb_funnel` | R | storefront repo (widget) | S, 1-2 d | low-med: lines split if properties differ [V]; hidden by `_` prefix [V] | Per-line T2 evidence that needs **no** Shopify propagation, because funnel lines are plain. Avoids the unstable parent-to-component behaviour entirely. |
| B2 | Widget calls the shared `stamp()` (cart attribute `_vc` map), **awaited**, before redirecting to cart/checkout ("Add & Go to cart") | R | storefront repo | S, 1 d | low | Removes the race between the redirect and the capture embed's page-load re-assert; the cart attribute is T1. |
| B3 | Registry fix: widen `list_unlisted.graphql:2` to `tag:vip` any status, and refresh `is_vip` from the `products/update` webhook | **R, mandatory [v5: BR-29]** (rev 3 made it conditional on the status answer; widening is harmless if VIP products are only ever unlisted) | this repo (`UnlistedProductSyncService`, `BundleWebhookService.php:28-33`) | S-M, 2-3 d | low-med: catalog grows beyond "unlisted"; the picker and `is_published` semantics need review. Product webhook tags field to be confirmed [U] | The registry is the delivery gate (5.8 #1). |
| B4 | `FunnelCatalogReader`: read-only "which funnels and bundles contain product X, as item or as trigger product". Back it with a small index table `funnel_product_index (funnel_id, product_id, role)` maintained in `FunnelService::save` (`:210-250`) and `saveDraft` (`:257-300`), rebuilt by the audit | G | this repo | M, 3-4 d | low (index drift is self-healing via the audit) | Coverage report and funnel-wizard warnings. Avoids JSON scans of `funnels.trigger`; GID normalisation in one place. |
| B5 | Emit `FunnelPublicationChanged` / `FunnelRemoved` from `FunnelSyncService::sync` and `remove`; `BundleOfferChanged` from `BundleSyncService` | G | this repo | S, 1-2 d | low | Single choke point for hooks (5.6.5). |
| B6 | Funnel wizard returns campaign-coverage `warnings[]` via an interface (`VipCoverageAdvisor`) injected in `FunnelService::prepare` (`:70-130`); null implementation when the campaign module is absent. **(rev 3) The funnel-side check evaluates only VIP campaign-flow members**: neither member campaign-flow = no warning at all; one = warnings about that member only; both = full check (5.2.10). Normal readings and other products in the funnel are never warned about. | G | this repo; wizard displays existing `warnings` | M, 3 d | low: warnings only, never errors | Prevention at the point of creation (scenario i). |
| B7 | `_zb_group` (one id per accept click) and `_zb_role` (`anchor` for the PDP product, `companion` for others) on funnel lines | N | storefront repo | S | low | Per-line ledger and analytics "bought via widget"; **not** used for delivery (R-NO-JOIN). |
| B8 | `funnel_order_lines (funnel_id, order_id, line_item_id, product_id, variant_id, role, group)` written by `FunnelTrackingService::recordOrder` (`:58-114`, which already loops lines) | N | this repo | M, 2-3 d | low | `funnel_orders` is per (funnel, order); a per-line ledger lets reports show "VIP companions sold through funnels under campaign C" and supports forensic repair. |
| B9 | Upsert funnel items on `(funnel_id, variant_id)` instead of delete-and-recreate (`FunnelService.php:399`, `:467`) | N | this repo | S-M, 2 d | medium: positions, unique constraint, duplicate variants rule already enforced at `:157-158` | Stable item ids. B4 keys on `(funnel_id, variant_id)`, so this is not needed for the design. |
| B10 | `products/update` handler: refresh `unlisted_products.is_vip` and raise the VIP-lost finding; extend `flagFunnels` (`BundleWebhookService.php:110-133`) to raise coverage findings when an offer product that is a VIP campaign-flow product (rev 3: no others) is deleted/unpublished/loses VIP | G | this repo | S, 1-2 d | low | Cuts registry lag from up to an hour to seconds; scenarios viii and ix. |
| B11 | Click endpoint `POST /api/bundle-app/proxy/click` next to `events` (`routes/shopify-app.php:83-89`, `ProxyController.php`) | R (part of the base design, 7.3) | this repo | S | low | Reuses the signed proxy; the widget's existing `events` beacon pattern. |
| B12 | Verify the Cart Transform / Discount Function repo does not strip `_`-prefixed line properties and registers no `lineExpand` for funnel lines | verify | function repo | S | n/a | Experiment 10 #2, [U]. |

**Rejected for the bundle app**: stamping `_vc` on a native bundle parent (propagation unstable); putting campaign logic in the Discount Function; foreign keys from funnels to campaigns (coupling); moving delivery logic into the bundle app; making funnel saves fail on campaign state.

**Widget reading the campaign token from storage**: covered by B1/B2 through the shared capture module. The widget does not own the storage; it calls the helper.

**"funnel -> VIP products" lookup**: B4. **Events**: B5 (Laravel events, not webhooks, because both apps share the codebase). **`funnel_orders` as per-order bundle ledger**: already true; B8 makes it per line.

### 5.8 (h) Design critique: the five most likely production failures

| # | Failure | Likelihood and impact | Mitigation |
|---|---|---|---|
| 1 | **Registry blind spots.** VIP eligibility now decides delivery, and the registry is `status:unlisted` products refreshed hourly (`list_unlisted.graphql:2`, `routes/console.php:76-79`). A listed (ACTIVE) VIP product, a product tagged in the last hour, or a tag removed in Shopify yields a paid line classified non-VIP: **no email, silently**. | High likelihood, high impact, and invisible. | Widen the registry to `tag:vip` any status (B3); near-real-time refresh from `products/update` (B10); live lookup for unknown product ids at derivation (5.2.2); late-classification sweep (5.6.6); CRITICAL finding on VIP-lost (scenario viii); **daily unit-less VIP audit** comparing Shopify paid lines to units. |
| 2 | **Wrong or generic email sent without anyone noticing.** The chain makes the system always send something: a default body where the admin intended a campaign body (P2 never linked), or recency choosing the unintended of two bodies. Nothing fails, so nothing alerts. | Medium-high likelihood, medium impact (brand/content, not revenue). | Coverage report and funnel warnings (5.6.4); `template_source` visible and filterable on every delivery; digest "sent as `product_default` under campaign C: N"; per-campaign `fallback_policy = default | hold` (hold instead of default for campaigns whose default would be wrong, e.g. time-limited offers) **[v5: not offered in v1, BR-47]**; CONFIRM at activation with missing bodies. |
| 3 | **Native bundle parent resolution.** The parent is absent as an order line [LEAD]; `line_item_groups[]` fields are unconfirmed; GraphQL is an extra call that can fail or be rate limited. A wrong choice gives a missing or double email. | Medium likelihood if P1 is a native bundle (residual Q1, experiment #2), high impact on that SKU. | `pending_resolution` hold with retries then components fallback plus finding; unique `(order, unit_key)` makes double emails impossible for a stable plan; **[v5: BR-41 reverses the default: `components` by default, parent only by per-bundle opt-in]** per-parent switch; captured real payloads as fixtures (dev-store experiment #2); metric on resolution failures. |
| 4 | **Derivation drift creating duplicates.** A sweep, replay or registry change re-derives a group differently from the first time (parent unit exists, sweep creates component units), giving two emails. Cancel/refund guards testing the wrong table (`CampaignOrderCancelledHandler.php:83`) lose events. | Low-medium likelihood, medium impact (customer annoyance, support cost). | Persist the derivation plan per order and only ever add units for lines absent from it (I-7); sweeps never re-plan a group; guards switched to the registry; concurrency test with replay + sweep. |
| 5 | **Held queue neglected or noisy.** `pending_template` is safe only while someone releases it. Unwatched, a paid customer waits past 7 days; over-alerting trains admins to ignore it (alert fatigue was already the rev-1 concern for organic purchases). | Medium likelihood, medium-high impact late. | Auto-release on `TemplateChanged`; in-app queue with oldest-age badge; due-24h escalation once per unit; daily digest; defaults on every VIP campaign-flow product as a **launch gate** so held is rare; health check extended. **(rev 3)** No product default exists today, so at launch every existing VIP campaign-flow product is MISSING and the held queue would be the normal path until the bodies are authored (Q19): treat authoring as a hard prerequisite of phase 8, not a polish item. |

Honourable mentions, now lower risk by design: Shop Pay dropping attributes and Safari storage caps only change **which variant**; property propagation is never relied on; Klaviyo click-tracking opt-outs reduce T4 but not delivery; webhook ordering is handled by the existing throw-and-retry plus registry-based guards.

Rev 4: the five failures above were written for a pair. Section 5.9.15 adds the failure modes that appear only when a funnel or bundle holds N products.

### 5.9 (i) Design for N, not 2 (rev 4)

Requirement R11: a funnel or bundle holds N products, any number. Rev 3 already decided eligibility, routing and template resolution per product; this section states the invariants, then restates every affected rule for N. Nothing here changes a rev 3 rule for N = 2; it makes the rule explicit for any N and fixes the places that only worked for a pair (2.8).

#### 5.9.0 Design for N, not 2: the invariants

| # | Invariant |
|---|---|
| N-1 | **No rule names P1 or P2.** Every rule is a predicate over one line or product, or an aggregate over the set of lines of the order. Examples with P1 + P2 are the N = 2 instance only. |
| N-2 | **Units are independent.** A unit's state transitions read only that unit, its template inputs and the frozen order evidence. A failed, held or cancelled unit never changes a sibling's state, schedule or template. |
| N-3 | **Order status is derived, not decided.** It is an aggregate function of the unit states (5.9.7). Nothing waits on "all units ready". |
| N-4 | **Identity is by product, not by position or pair.** At most one delivery per `(order, unit_key)` where a plain unit's key is `product:{product_id}`; lines of the same product are members of that unit (5.9.6). Funnel item order, count and ids never enter the key. |
| N-5 | **Template resolution is evaluated independently per product** through the same 4-step chain, against the same frozen evidence (5.9.3). Any mix of campaign-linked, differently-linked, VIP unlinked, non-VIP and Reading-flow products is legal in one order. |
| N-6 | **Bounded work.** Per order: a constant number of set-based queries (registry, campaign products, existing units) plus O(N) in-memory work and O(N) unit rows; external calls are per unit only where unavoidable (send, fulfil) and the live registry lookup for unknown products is **one batched** call for all unknown ids. |
| N-7 | **Notifications aggregate per order.** One admin message per order for any number of failed or held units, not one per unit. |
| N-8 | **Customer-facing volume is governed.** N emails to one address are spaced deterministically and subject to a per-customer minimum gap; the default is still one email per product (5.9.9). |
| N-9 | **Guardrails list all members.** Warnings and the coverage report name every uncovered VIP campaign-flow member, grouped by status, with a capped display and an exact count; advisors take a list of product ids in one call (5.9.10). |
| N-10 | **Limits are explicit and tested at the boundary.** No hard-coded N in delivery code; the real bounds are our funnel cap (20) and bundle cap (30) and Shopify's (3.6). Exceeding an operational threshold raises a finding, never a failure (5.9.12). |

#### 5.9.1 The per-product delivery rule for N lines

For an order with lines L1..Ln (n unbounded by design):

1. Classify each line **once**, by its own product (5.2.2). Classes: Reading-flow, ambiguous, **VIP campaign-flow**, other. Classification is snapshotted in `order_unit_plans` (7.1).
2. Group the VIP campaign-flow lines into delivery units (5.9.6): one unit per distinct product id for plain lines, one unit per native bundle group whose parent is a VIP product in `parent` mode (5.2.3).
3. Every unit is created `pending` or `pending_template` independently. Evidence is gathered once per order (5.2.5) and each unit selects its own campaign among the frozen evidence.
4. Each unit has its own `scheduled_at` (5.9.9), template, state, send, fulfilment and refund handling.
5. The order-level view is the aggregate of the units (5.9.7).

No step looks at how many lines the order has, which line was "first", or which product is "the anchor", except the optional stagger **order** (5.9.9), which is presentation only.

#### 5.9.2 Routing table for N (mixed classes in one order)

The routing table of 5.2.2 is per product and so already N-safe; the order-level consequence is below. Example: the owner's mix of six products in one funnel order (2 linked to campaign C1, 1 linked only to campaign D, 1 VIP unlinked, 1 non-VIP, 1 Reading-flow), customer clicked C1 on the anchor.

| Product | Class | Served by | Unit | Campaign basis (5.2.5) | Body (5.2.4) |
|---|---|---|---|---|---|
| A (anchor, linked to C1, clicked) | VIP campaign-flow | Campaign flow | `product:A` | `explicit_click` C1 | C1 body (`campaign_specific`) |
| B (linked to C1, not clicked) | VIP campaign-flow | Campaign flow | `product:B` | `linked_click` C1 (C1 has a B link) | C1's B body |
| C (linked only to D) | VIP campaign-flow | Campaign flow | `product:C` | `ambient` C1 (D has no evidence) | C's product default (never D's body) |
| E (VIP, no links) | VIP campaign-flow | Campaign flow | `product:E` | `ambient` C1 | E's product default, or held if none |
| F (non-VIP) | other | warehouse | none | none | none, no check, no warning |
| G (Reading product, automation on) | Reading flow | Reading flow | none (campaign module) | `reading_flow` in the audit | Reading flow's own email |

Result: **four** campaign-flow units and four emails from this module, one Reading-flow email from the other flow, one warehouse item. Adding a seventh or tenth product of any class adds rows to this table and changes nothing about the others.

#### 5.9.3 Template resolution chain per product (N independent chains)

The chain of 5.2.4 runs once per unit. There is no cross-unit input: unit B's chain never reads A's campaign, body or state, only the frozen evidence list and its own product. Consequences for N:

- A mix such as "2 linked to C1, 1 linked to D, 1 unlinked VIP" is just four independent chain evaluations (table above).
- Evidence with several campaigns (customer clicked C1 on A and D on C) is also per unit: C selects D through step 1 (`explicit_click` for product C) and A selects C1; the others pick by step 2 (most recent evidenced campaign that links them) or step 3.
- A missing template on one product holds **that unit only**; its siblings send on schedule (N-2).

#### 5.9.4 Scenario table with N-item examples

Notation: A..H are VIP campaign-flow products unless stated; C1, D campaigns; "click on C1" means the customer arrived through C1's link for the anchor A.

| # | Scenario | Outcome |
|---|---|---|
| N1 | **N = 3, all VIP**, A and B linked to C1, C unlinked | Three units. A: C1 explicit. B: C1 linked. C: product default, ambient C1. Three emails, staggered. Aggregate `all_sent` after the third. |
| N2 | **N = 5, all VIP**, all linked to C1 | Five units, five C1 bodies. Aggregate flows `scheduled` -> `partially_sent` -> `all_sent`. |
| N3 | **N = 5, k = 3 of 5 VIP** (three VIP, one non-VIP, one Reading-flow) | Three units, three emails; the non-VIP is fulfilled by the warehouse; the Reading product by the Reading flow. Aggregate counts only the three units. |
| N4 | **N = 10, k = 1 VIP** | One unit, one email. The other nine are never evaluated, warned about or listed (R-SCOPE). |
| N5 | **N = 6, none VIP** | No units, aggregate `none`. Order still attributed for reporting if evidence exists (scenario 6). |
| N6 | **Mixed linkage** (owner's mix, 5.9.2) | Four units with four different outcomes; one unit's missing default holds only that unit. |
| N7 | **Duplicate of the same product in one bundle** (A twice via two variants, or A as two lines because properties differ) | One unit `product:A`, both lines members (`duplicate_same_product`). One email. Fulfilment covers both lines. |
| N8 | **Same product in two different funnels in one cart** (A is an item in funnel F1 and F2; widget adds A under both, giving two lines with different `_zb_funnel`) | One unit `product:A`. Two `funnel_orders` rows (one per funnel), unchanged. Whether the Discount Function applies one or both funnel discounts to A is a funnel concern and **[U]** (check #15). |
| N9 | **Quantity 3 of product B** (funnel quantity up to 99) | One unit, one email; `quantity = 3` stored for the admin and refund arithmetic. |
| N10 | **Native bundle of N = 8 components** (6 VIP, 2 non-VIP), parent VIP, mode `parent` | One parent unit, six `covered_vip` member lines, two `passenger_non_vip`. One email. Mode `components`: six units. |
| N11 | **Native bundle of 30 components** (cap) | Same rules; 30 lines in the payload; derivation is O(30). Test at the boundary (9.1). |
| N12 | **Same order, two native bundles** (two groups) plus three plain funnel lines | Two group units (or their component units) plus three product units; keys cannot collide (`group:{id}` vs `product:{id}`). |
| N13 | **Refund of one item among N** | Only that unit is cancelled if unsent (5.9.8); the others are unaffected. |
| N14 | **Customer buys N = 4 and two units are held for missing defaults** | Two emails sent on schedule, two held; aggregate `partially_sent`, escalated to `needs_attention` near the due date of the held units. |
| N15 | **Funnel later grows from 2 to 4 items** (campaign C1 linked to A only) | Orders after the edit produce up to four units; coverage recomputed for the two added products against every campaign linked to any member (5.9.5). |

#### 5.9.5 Late-created or edited funnels with N (adding the 3rd, 4th item later)

Safety by construction is unchanged (5.6.1): no later edit can strand a paid VIP unit. For N the guardrail logic has three additions:

1. **Diff by product-id sets.** Items are deleted and recreated on every save (`FunnelService.php:399`, `:467`), so the event carries `before` and `after` sets of normalised numeric product ids (via `Gid::toId`), never item ids. Added = after minus before; removed = before minus after.
2. **Recompute the right pairs.** For each **added** campaign-flow product X, check X against every campaign C that links **any** member of the funnel (X becomes a new companion to each of them). For each **removed** product, close the findings of its pairs with this funnel. Members that did not change are not rechecked unless a campaign link or body changed (a different trigger).
3. **One summary, N findings.** The save response carries one summary warning plus one entry per uncovered product (5.9.10); the findings table keeps one row per `(campaign, product, funnel)`, so resolving one product clears one row.

#### 5.9.6 Delivery-unit identity and idempotency key for N lines

Rev 3 keyed a plain unit on `line:{shopify_line_item_id}`. For N that creates duplicate emails whenever the same product is on more than one line (2.8 #3, N7, N8). Rev 4 changes the **plain** unit key; group units are unchanged. **[v5: confirmed as BR-36; the same-product and quantity consequences are RECOMMENDED-DEFAULT BR-37 and BR-38 and still need a client yes (Q15, Q23).]**

| Unit kind | `unit_key` | Members (`delivery_unit_lines`) | Why |
|---|---|---|---|
| Plain product unit | `product:{product_id}` | every line of that product in the order, with its variant, quantity and funnel property | One email per product per order (owner's rule); order of lines and count irrelevant. |
| Native bundle parent unit | `group:{sales_line_item_group_id}` | the group's `covered_vip` and `passenger_non_vip` lines | unchanged (5.2.3) |
| Component unit in `components` mode, or parent not VIP | `product:{component_product_id}` | the component line(s) of that product | same as plain; if the same product is also on a plain line, it is one unit |

- **Idempotency key:** unique `(shopify_order_id, unit_key)`. Derivation is `firstOrCreate` on it, plus a **member-line check**: before creating, look for an existing unit that already holds any of the product's line ids (covers legacy rows keyed `line:{id}` created before the migration). A replay, a retry, the late-classify sweep or an order edit adding another line of the same product can only add a member, never a second unit.
- **Identity inputs that must never be used:** funnel item id (unstable), line position, funnel id, `_zb_group`, the number of lines. Only order id and product id (or group id).
- **Different products that share a title or SKU** are different units. **The same product with different variants** is one unit; the template is per product (`campaign_products` is unique per (campaign, product)), not per variant.
- **Kill switch:** `delivery.dedupe_same_product` (default `true`). Off: the plain key is `line:{id}` again and duplicates email separately (Q23).
- **Cost:** `delivery_unit_lines` gets one row per line; for N units with m members each, N x m rows, still O(lines).

#### 5.9.7 Per-unit independence and the order-level aggregate

Per-unit states are those of 5.2.7. Rev 4 adds the **derived order status**. It is computed from the unit states of the order (units with state `covered` or `cancelled` are excluded), never stored as authority, and may be cached in a summary column for the admin list.

| Order status | Condition (evaluated top to bottom, first match wins) |
|---|---|
| `needs_attention` | any unit `failed`, or any held unit (`pending_template`, `pending_resolution`) within the escalation window of its due date or overdue (5.2.4) |
| `none` | no countable units (no campaign-flow product, or all cancelled) |
| `all_sent` | every countable unit `sent` |
| `partially_sent` | at least one unit `sent` and at least one not `sent` |
| `held_missing_template` | no unit `sent` yet and at least one held unit, the rest scheduled |
| `scheduled` | every countable unit `pending` or `sending`, none held, none sent |

Rules: (1) the aggregate **never** gates a unit: a unit sends when its own `scheduled_at` is due and its own template resolves, whatever the aggregate says (N-2); (2) a unit's failure does not cancel or delay siblings; (3) refunds and cancellations act per unit (5.9.8); (4) the status is recomputed from the rows, so a unit released from held to scheduled moves the aggregate without any event ordering concern; (5) the admin order view lists every unit with its own status and template source, the aggregate is only the headline.

#### 5.9.8 Fulfilment of N lines, partial fulfilment, refunds and cancellation of individual items

| Event | Rule for N |
|---|---|
| Fulfilment | Per unit, after that unit is `sent` (`MarkCampaignOrderFulfilledJob.php:62`): all member lines of the unit in one `fulfillLineItems` call. N units staggered over time give N fulfilments and the order shows partially fulfilled until the last campaign unit is done. **Lines of non-campaign products are never touched** (the warehouse fulfils them), so the order may stay partially fulfilled by design. Whether Shopify limits the number of fulfilments per order, or handles fulfilling individual component lines of a native bundle, is not documented [U] (check #13). Note the bundles help page says component lines are handled separately in split fulfilments [V-help], which supports it but is not a test. |
| Partial fulfilment | A fulfilment error on one unit sets that unit's `fulfillment_error` and a retry; it does not change the email status or any sibling (existing behaviour, `MarkCampaignOrderFulfilledJob.php:82-101`). |
| Cancel the whole order | Cancel every unit in a cancellable state (5.2.8); `sent` stays `sent`. |
| Refund of one item among N (plain unit) | Cancel that unit if unsent and the refunded quantity covers **all member lines** of the unit; if the unit has several member lines (duplicates, N7) and only some are refunded, record `partial_refund` and keep the unit. |
| Refund of one component among N (parent unit) | Per 5.2.8: cancel the parent unit only when all `covered_vip` lines are refunded; otherwise `partial_refund` for the admin. |
| Refund of several items in one `refunds/create` | Map refunded line ids through `delivery_unit_lines` in one query; apply per unit; result is a set of independent transitions (N-2). |
| Refund after `sent` | Recorded only; nothing is unsent. |

#### 5.9.9 Email volume, send staggering, per-customer limits and deliverability

Facts from the code (2.8 #1): all units of one order share one `scheduled_at`; the dispatcher claims up to `batch_size` (100) due rows per run and queues one send job per row; there is no per-customer spacing and no throttle. For N = 2 this was tolerable; for N = 10 a customer receives ten emails in one minute. Rule: **keep one email per product** (owner's rule, Q22) and govern how they are released.

| Decision | Recommendation | Why [I] |
|---|---|---|
| Ordering | Release in the order the products first appear in the order's line items (**[v5: BR-54: not funnel position, because delivery never reads funnels or `_zb_*`]**; rev 4 said funnel position, anchor first). Order is stored as `unit_seq` on the delivery row. | The customer sees the product they came for first; reproducible. |
| Stagger | `scheduled_at(unit_i) = base + i x gap`, where `base` is the order's existing random 3-7 day or same-day time (`ShippingScheduleResolver.php:28`) and `gap` is `delivery.stagger_minutes` (default 10, range 0-60). Set at unit creation and kept on replay. Same-day upgrades (`CampaignOrderUpdatedHandler`) pull forward the base; **[v5: BR-53: the offsets must be recomputed, because `expediteOrder` writes one identical time to every unclaimed unit, `CampaignDeliveryLifecycle.php:263-276`]**. | Removes the burst, keeps the 3-7 day window meaning, needs no new job. |
| Per-customer minimum gap | At claim time the dispatcher skips a due unit if another unit for the **same normalised `customer_email`** was claimed or sent less than `delivery.per_customer_min_gap_minutes` ago (default 5); it is picked up on the next run (still `pending`). **[v5: BR-55 bounds the total deferral to 60 minutes.]** Covers N units across orders as well as within one. | Protects against bursts from two orders placed minutes apart. Implemented as one conditional query in `dispatchDue` (index on `(customer_email, sent_at)`). |
| Dispatcher batch | Keep `batch_size` 100; because of the gap rule a single customer contributes at most one unit per gap window to a run, so one large order cannot crowd out other customers' deliveries. | Fairness. |
| Release after held | The existing release job (5.6.6) schedules released units at now plus a bounded random offset (0-30 min); for several units of one order apply the same stagger on top. | A late default authored for many orders must not burst the mailer or one inbox. |
| Digest | **Not default.** Optional `delivery.digest.threshold` (off): when N units are due for one order and N is at least the threshold, send one email listing all readings. If enabled it must be a separate state (`digest_member`) and is a product decision (Q22). | The owner's rule is one email per product; a digest changes the product experience, and the email frame and per-product templates are not designed for composition. |
| Duplicate of the same product | One unit, one email (5.9.6). | Prevents the only genuine "same email twice". |
| Deliverability | Distinct subjects per product (the product's own `email_subject`), consistent From, tracking links on the middleware domain; avoid identical subjects for N emails. Mailbox-provider thresholds for bursts are not documented to this project's knowledge, so treat the stagger as risk reduction, not a guarantee [U]. | Identical subjects and bursts look like bulk mail [I]. |
| Admin alerts | One aggregated message per order listing every failed or held unit, instead of one per unit (`CampaignOrderPaidHandler.php:148-169` today). Debounce per order for 15 minutes. | N-7; avoids N admin emails (2.8 #2). |
| Rate of Klaviyo mirror events | One `unique_id` per unit; batched queue; the Klaviyo write tiers (3.1) allow bursts of N well under XS limits for N <= 15 per order. | Optional mirror stays safe for N up to about 15 per order per minute [I]. |

Open knobs: Q21, Q22, Q25.

#### 5.9.10 Admin coverage report and funnel-side guardrail for N

Rev 3 wording said "the companion". For N there are `m` companions (m up to N - 1, or N when none is the clicked one). Changes:

- **Report rows.** One row per `(campaign, linked product, via funnel or bundle, VIP campaign-flow member)`. The campaign page groups them: "Funnel BF set (live): 3 uncovered VIP products: A (default body), B (MISSING), D (default body)" with an expandable list. Severity of the group is the **maximum** member severity; the group shows counts per status (`campaign_specific`, `product_default`, `generic_default`, `MISSING`).
- **Funnel-side warning text** (in `warnings[]`, B6), one summary plus one line per product:

  - Summary: `Campaign "Black Friday" promotes 1 product in this funnel. 3 other VIP products here are not covered by that campaign: they will send their default email (2) or be held (1).`
  - Lines: `Spirit Message: default email will be sent.` / `2027 First Look: no email body exists, delivery would be held until one is written.` / `Selfie Reading: default email will be sent.`
  - Display cap: first 10 lines, then `and k more`; the summary carries the exact counts. Non-campaign-flow members are never named (R-SCOPE).
- **Advisor interface takes a list.** `VipCoverageAdvisor::advise(array $memberProductIds): CoverageAdvice` is called **once** per funnel save with all N normalised product ids; it must not be called once per item (avoids N queries and N Shopify calls; rev 3 B6 interface refined).
- **Performance of the check.** Set-based, no per-product queries: (1) one `funnel_product_index` query for all funnels containing any linked product; (2) one query for all members of those funnels; (3) one `unlisted_products` `whereIn` for the registry; (4) one `email_reading_products` `whereIn` for the automation discriminator; (5) one `campaign_products` query with `response` existence for the campaign and one for the Evergreen defaults; classification and status are computed in memory. Cost O(F x N) rows with a small constant number of queries; with N <= 20, a campaign linking 20 products and 50 funnels this is tens of kilobytes of rows. This is the N + 1 avoidance: **forbid** `->each(fn ($product) => query)` patterns; add a query-count test (9.1).
- **Which members are evaluated.** Still only VIP campaign-flow members (5.2.10): with N members and k of them campaign-flow, the check evaluates exactly k, produces up to k findings and names none of the other N - k.
- **Findings** stay one row per `(type, campaign, product, via)` (7.1), so the number of findings is bounded by campaigns x members x funnels and each is individually resolvable.

#### 5.9.11 Webhook processing cost and timeouts for N lines

- **Intake is independent of N.** The inbox stores the payload and returns inside Shopify's 5 s window (rev 2, existing `WebhookInbox`); processing is queued. N only affects the job.
- **Derivation job.** One pass over the lines, set-based registry lookup, one batched live lookup for unknown product ids (`nodes(ids:)` style, chunked by 100 as in `BundleCatalogService.php:77`), one insert per unit. Expected cost grows linearly; at N = 30 the dominant cost is the unit inserts (30 rows plus members), well within a normal job. Job `timeout` and `tries` unchanged; if the derivation can partially complete, the stored plan plus `firstOrCreate` makes a retry resume safely (I-7).
- **Queue per unit.** Sends are already one job per unit (`SendCampaignEmailJob`); fulfilment one job per unit (`MarkCampaignOrderFulfilledJob`). Derivation stays one job per order, not one per line, so a large order cannot fan out into a webhook storm.
- **Batching.** Admin failure notices are aggregated (5.9.9); coverage recompute on funnel save is one job per funnel event carrying the product-id diff.
- **Order edits and unrelated webhooks.** `orders/updated` for a many-line order is handled by the existing registry-guarded throw-and-retry path; no per-line external call.
- **Unknown:** the maximum order webhook payload size for large orders and bundles (3.6, [U]); the design never needs the payload to be complete beyond `line_items`, `line_item_groups` and `note_attributes`, and falls back to GraphQL for the group parent.

#### 5.9.12 Data model sizes, indexes and operational thresholds for N

| Item | Sizing for N | Index / guard |
|---|---|---|
| `campaign_deliveries` | at most one row per unit: N rows per order (plus none for non-VIP lines) | unique `(shopify_order_id, unit_key)`; dispatcher index `(status, scheduled_at)` (add if absent); `(customer_email, sent_at)` for the per-customer gap; `unit_seq` smallint |
| `delivery_unit_lines` | one row per line, about N x m | unique `(delivery_id, shopify_line_item_id)`; index `(shopify_line_item_id)` for refund mapping |
| `order_unit_plans.plan` | JSON, about 150-250 bytes per line (rev 4 estimate [I]) | one row per order; MySQL JSON is not a bottleneck at hundreds of lines |
| `order_attributions.evidence` | one entry per distinct click, not per line | independent of N |
| `campaign_coverage_findings` | up to campaigns x members x funnels | unique key (7.1); recomputed set-wise |
| Funnel storefront metafield | **[v5: the binding limit is the 10,000-byte Function config, BR-71; 128 KB is only the storage limit]** grows with N x active funnels; limit 128 KB (3.6); [I] about 0.4-0.6 KB per item | monitor serialised size in `publishConfig`; warn the admin at 80 KB; fail loudly (not silently) above the limit; trim `design` and `translations` duplication if needed |
| Native-mode automatic discounts | up to one per distinct discount group; N = 20 with distinct values means many | surface a warning in the wizard when groups exceed a threshold (default 5); prefer Function mode (funnel app concern) |
| Operational threshold | `delivery.max_units_warn` (default 30): above it, raise a finding and widen the stagger; never refuse the order | N-10 |

#### 5.9.13 Attribution token stamping on N lines (widget)

Updates 5.1 and B1/B2/B7 for N:

- **Every line the widget adds gets the same stamp**, in one `add.js` request carrying all N lines (or `cartLinesAdd`, up to 250 lines per request [V]): `_vc` (the session token), `_zb_funnel`, `_zb_placement`, `_zb_group` (one id per accept click) and `_zb_role` (`anchor` for the PDP product, `companion` for the rest), plus optional `_zb_idx` (funnel position). The role and index are for the ledger and analytics only; delivery never reads them (R-NO-JOIN) **[v5: BR-54: stagger order is the order's own line order]**.
- **The cart attribute is still the primary carrier (T1).** Value `_vc` = compact JSON list of `{token, timestamp}` entries (**[v5: BR-03]**; rev 4 used a map `{product_id: token}`), one per valid click (bounded to the 10 most recent), **not** one per line, so its size is independent of N.
- **Lines with identical variant and identical properties merge**; differing `_zb_group` per accept click keeps separate accepts as separate lines. Delivery collapses them back to one unit per product (5.9.6), so the split is harmless.
- **Evidence mapping for companions.** A companion line carrying the session token does not make the companion "clicked". `product_hint` comes from the token's own product (the anchor), so companions fall to step 2 or 3 of 5.2.5, exactly as before; N does not change this.
- **Native bundle with N components:** never stamp the parent line (propagation unstable [LEAD]); the cart attribute carries it.
- **Limits.** The Ajax Cart reference gives no limit on the number or size of line properties or attributes [V absence], so keep stamped values short (tokens are 8-10 characters) and test at N = 20 (check #14).

#### 5.9.14 Roadmap effort delta

See 9.2. The N work is mostly within existing phases: stagger and per-customer gap in phase 4, aggregate order status and notification aggregation in phase 5, batched coverage and list-based advisor in phase 6, boundary fixtures throughout.

#### 5.9.15 Critique: N-specific failure modes

| # | Failure that appears only with N products | Likelihood and impact | Mitigation |
|---|---|---|---|
| N-F1 | **Email burst to one customer.** All N units share one `scheduled_at` (2.8 #1); the customer gets N emails in one minute; some may be filtered or look like bulk mail. | High at N >= 4, medium impact (deliverability, brand). | Stagger by `unit_seq` and per-customer minimum gap (5.9.9); distinct subjects; tracked metric "emails per customer per hour". |
| N-F2 | **Duplicate emails for the same product** (two variants, two funnels, properties splitting a line). | Medium, low-medium impact. | Product-level unit key with member lines (5.9.6); `dedupe_same_product` switch. |
| N-F3 | **Warning fatigue and unreadable warnings.** N members with several gaps produce a wall of text or N separate warnings per save. | Medium. | One summary plus capped lines, grouped by status (5.9.10); findings individually resolvable; default-only products shown as info not as errors. |
| N-F4 | **N + 1 queries** in the coverage check or the funnel-side advisor (a query per member, per campaign, per funnel). | Medium on large funnels; slow funnel saves. | Set-based queries, list-based advisor, query-count test (5.9.10, 9.1). |
| N-F5 | **Admin alert storm.** N failed or held units give N emails (2.8 #2). | Medium. | One aggregated alert per order, debounced (5.9.9). |
| N-F6 | **Partial order that nobody owns.** The aggregate `partially_sent` for days looks like a stuck order but is the expected result of staggering plus held units. | Medium (support noise). | Derived aggregate with `needs_attention` only on failure or near-due held (5.9.7); admin headline plus per-unit list. |
| N-F7 | **Late funnel growth misses a pair.** Adding a 3rd or 4th item only compared to the *clicked* campaign link, not to every campaign linked to any member (5.9.5), or diffed by unstable item ids. | Medium. | Diff by product-id sets, recompute against every campaign linked to any member. |
| N-F8 | **Metafield size or discount-group limits hit silently** as N and funnel count grow (2.8 #6-#7). | Low-medium, high impact when it happens (offer disappears). | Size monitoring and wizard warnings (5.9.12); fail loudly. |
| N-F9 | **Per-line stamping gaps.** One of N lines misses the token (split add calls, a failed `add.js` mid-way), so evidence differs line to line. | Low-medium. | Evidence is order-level (cart attribute); line stamps are redundancy only; single request for all lines; unit evidence never requires the line stamp. |
| N-F10 | **Cart-level limits and Function budget at large N** (cart line cap [LEAD], Function instruction limits [U]) fail the add or the discount only at large N. | Low (N capped at 20 and 30) but unverified. | Boundary tests at 20 and 30 (check #14); the delivery design does not depend on the discount. |
| N-F11 | **Refund of one of N items cancels the wrong unit** (for example by funnel position or product title rather than line id). | Low, medium impact. | Map by line id through `delivery_unit_lines` only (5.9.8). |

---

## 6. Target architecture

### 6.1 Component view

```mermaid
flowchart LR
  subgraph Klaviyo
    K1["Campaign email<br/>button URL = PDP?vc=TOKEN<br/>UTMs on"]
    K2["Profile + Clicked Email events"]
    K3["Custom metric: VIP Delivery Sent<br/>reporting / suppression"]
  end
  subgraph Shopify
    S1["PDP + Funnel widget<br/>theme app extension"]
    S2["App embed: capture.js<br/>click beacon + cart stamp"]
    S3["Cart / Checkout"]
    S4["Web pixel: checkout_completed echo"]
    S5["Webhooks orders/paid, updated, cancelled, refunds, products/update"]
    S6["Admin API: fulfillmentCreate, order and product lookup"]
  end
  subgraph Middleware["Laravel middleware"]
    M1["App proxy endpoints<br/>click, pixel-echo, events - signed"]
    M2["Click ledger"]
    M3["Webhook inbox - existing"]
    M4["VIP registry<br/>unlisted_products.is_vip + routing"]
    M5["Unit derivation<br/>lines, native groups, covered"]
    M6["Attribution resolver<br/>tiers T1-T5 -> frozen evidence"]
    M7["Template resolver<br/>campaign, default, generic, hold"]
    M8["Delivery lifecycle - existing<br/>pending_template, pending, sending, sent"]
    M9["Scheduler + send job - existing"]
    M10["Admin panel<br/>links, queues, repair"]
    M11["Coverage service + findings<br/>audit, release-held, late-classify"]
    M12["Klaviyo client<br/>events read/write"]
  end
  subgraph Funnels["Scott Bundles backend - same repo"]
    F1["FunnelService / FunnelSyncService<br/>emit FunnelPublicationChanged"]
    F2["FunnelCatalogReader<br/>funnel_product_index"]
  end
  K1 --> S1
  S1 --> S2
  S2 -- beacon --> M1 --> M2
  S2 -- cart attr + line props --> S3
  S3 --> S5 --> M3 --> M5
  S5 -- products/update --> M4
  M4 --> M5
  S4 -- echo --> M1
  M2 --> M6
  M5 --> M6
  M12 <--> K2
  M6 --> M12
  M5 --> M8
  M6 --> M7
  M7 --> M8 --> M9
  M9 --> S6
  M9 --> K3
  M10 --> M2
  M10 --> M7
  F1 -- events --> M11
  M11 -- reads --> F2
  M11 --> M10
  M11 -- release held --> M8
```

### 6.2 End-to-end sequence

```mermaid
sequenceDiagram
  autonumber
  participant C as Customer
  participant K as Klaviyo
  participant P as Shopify PDP + capture.js + funnel widget
  participant X as Middleware
  participant H as Shopify Cart/Checkout
  participant W as Shopify webhooks
  C->>K: clicks button (tracked link)
  K-->>C: 302 to https://store/products/h?vc=TOKEN&utm_*
  C->>P: GET PDP (shows P1 + P2 funnel offer)
  P->>X: POST /apps/scott-bundles/click {token, visitor, ts} (signed)
  X->>X: insert click_ledger (token -> campaign C1 + product P1)
  P->>P: store token map locally (if consent)
  C->>P: Add and go to cart (funnel widget adds P1 and P2)
  P->>H: /cart/add.js lines P1, P2 with _vc, _zb_funnel, _zb_group
  P->>H: await /cart/update.js attributes {_vc: map} then redirect
  C->>H: Checkout and pay
  H-->>W: orders/paid (note_attributes, line_items, groups)
  W->>X: POST /webhook/order-paid-campaign (HMAC)
  X->>X: inbox store + dedupe, queue job
  X->>X: classify lines by VIP registry, derive units (P1, P2), store plan
  X->>X: evidence T1/T2 -> order_attributions row (frozen)
  X->>X: create deliveries per unit, scheduled_at 3-7 d, state pending or pending_template
  opt no evidence yet
    X->>K: T3/T4 lookups before due date (changes variant only)
  end
  Note over X: dispatcher at due time: select campaign per unit, resolve template, claim
  X->>C: email for P1 (C1 body) and email for P2 (C1 body or product default)
  X->>H: fulfillmentCreate per delivered unit lines (notify=false)
  X->>K: optional custom event VIP Delivery Sent (unique_id)
```

### 6.3 Per-line decision flow (derivation and template chain)

```mermaid
flowchart TD
  A["Paid order line"] --> B{"Reading-flow product?<br/>automation enabled, not vip"}
  B -- yes --> R["reading_flow: ignored by campaign module"]
  B -- no --> C{"In VIP registry?<br/>live check if unknown id"}
  C -- no --> N["not a campaign-flow product: no row, no check, no warning<br/>its own flow or warehouse handles it"]
  C -- yes --> D{"Also automation-enabled Reading Product?"}
  D -- yes --> X["ambiguous: refused, admin notified, registry finding"]
  D -- no --> E{"sales_line_item_group_id set?"}
  E -- no --> U1["product unit product:ID (BR-36)"]
  E -- yes --> G{"Resolve group parent product"}
  G -- unresolved --> PR["pending_resolution: retry, then components fallback"]
  G -- parent is VIP, opt-in mode parent --> U2["one bundle-parent unit group:ID<br/>VIP components = covered"]
  G -- otherwise --> U3["product unit per VIP component"]
  U1 --> T
  U2 --> T
  U3 --> T
  subgraph T["Template chain at send time"]
    T1{"Campaign body for C, product?"} -- yes --> S1["send: campaign_specific"]
    T1 -- no --> T2{"Product default body?"}
    T2 -- yes --> S2["send: product_default<br/>still attributed to C"]
    T2 -- no --> H["pending_template: held, in-app queue, auto-release (generic step removed, BR-43)"]
  end
```

### 6.4 Late-change guardrails

```mermaid
flowchart LR
  subgraph Triggers
    L1["Campaign link created, deleted"]
    L2["Body created, edited, emptied"]
    L3["Campaign status changed"]
    L4["Funnel create, edit, activate, pause, delete"]
    L5["Bundle push or status"]
    L6["VIP tag flips, product deleted"]
  end
  L1 --> EV["Domain events"]
  L2 --> EV
  L3 --> EV
  L4 --> EV
  L5 --> EV
  L6 --> EV
  EV --> CV["Coverage service<br/>reads funnel_product_index and bundles"]
  EV --> RH["Release held units<br/>pending_template to pending"]
  CV --> FD["campaign_coverage_findings<br/>open, acknowledged, resolved"]
  FD --> UI["Admin queue + badge + daily digest"]
  CV --> GATE{"Admin action level"}
  GATE -- integrity --> BL["BLOCK"]
  GATE -- degradation with fallback --> CF["CONFIRM typed ack"]
  GATE -- coverage gap --> WN["WARN inline + finding"]
  NA["Nightly audit + late-classify + unit-less VIP audit"] --> CV
  NA --> RH
  subgraph Invariant["Unaffected by any of the above"]
    DL["Delivery path: registry -> units -> template at claim<br/>never reads funnels or links to decide eligibility"]
  end
```

### 6.4a The same flows for N lines (rev 4)

Per-order derivation as a loop over all N lines, with independent units and a derived aggregate:

```mermaid
flowchart TD
  O["orders/paid: N lines + line_item_groups"] --> B["Batch: registry whereIn, reading whereIn,<br/>ONE live lookup for all unknown product ids"]
  B --> LOOP{{"for each line i of N"}}
  LOOP --> CL["classify line i<br/>reading_flow / ambiguous / VIP campaign-flow / other<br/>snapshot in order_unit_plans"]
  CL --> KEY{"VIP campaign-flow?"}
  KEY -- no --> NEXT["next line"]
  KEY -- yes --> UK["unit_key = product:id (or group:id)<br/>find existing unit holding this product or line"]
  UK -- exists --> MEM["add line as member (duplicate_same_product)"]
  UK -- new --> NU["create unit_seq = k, scheduled_at = base + k x gap<br/>state pending or pending_template"]
  MEM --> NEXT
  NU --> NEXT
  NEXT --> LOOP
  LOOP -- all lines done --> AGG["order status = aggregate(units)"]
  NU -. "each unit independently" .-> CH["template chain with frozen evidence<br/>(per unit, no sibling input)"]
```

Order status as an aggregate of N independent unit states:

```mermaid
flowchart LR
  U1["unit 1: sent"] --> AG
  U2["unit 2: pending (scheduled)"] --> AG
  U3["unit 3: pending_template (held)"] --> AG
  UN["unit N: failed"] --> AG
  AG{"aggregate, first match wins"} -->|"any failed or held near due"| NA["needs_attention"]
  AG -->|"all sent"| AS["all_sent"]
  AG -->|"some sent, some not"| PS["partially_sent"]
  AG -->|"none sent, some held"| HM["held_missing_template"]
  AG -->|"all scheduled"| SC["scheduled"]
```

Dispatcher with the per-customer gap (N emails, one customer):

```mermaid
sequenceDiagram
  participant D as Dispatcher (every minute)
  participant DB as campaign_deliveries
  participant J as Send job
  loop for each due unit (batch 100, ordered by scheduled_at)
    D->>DB: claim if no unit for this customer_email claimed or sent within the gap
    alt gap not elapsed
      D-->>D: skip, unit stays pending, picked up next run
    else claimed
      D->>J: dispatch send job (claim token)
      J->>DB: resolve template, send, mark sent, queue fulfilment
    end
  end
```

### 6.5 Where each piece lives

| Piece | Where | Owner |
|---|---|---|
| Capture JS, app embed, `_vc` stamping, accelerated-button handling | Theme app extension (Scott Bundles app repo, outside this repo) | storefront dev |
| Funnel widget changes B1, B2, B7 | same storefront repo | storefront dev |
| Web pixel echo | App web pixel extension (same repo) | storefront dev |
| Click endpoint, pixel-echo endpoint | This repo, under the existing `api/bundle-app/proxy` group with `VerifyAppProxySignature` | middleware |
| VIP registry, unit derivation, template resolver, evidence, ledger | This repo, new, inside the Campaign Email context (ADR 0001 isolation) | middleware |
| Delivery lifecycle, scheduler, send, fulfilment | This repo, existing, extended with the new states | middleware |
| Coverage service, findings, audits | This repo, Campaign Email context; reads funnels through `FunnelCatalogReader` | middleware |
| Funnel events, index, wizard warnings (B4-B6, B10) | This repo, Bundle Funnels context | middleware |
| Klaviyo event read/write | Existing `KlaviyoApiClient` extended | middleware |
| Admin link builder, queues, product defaults page | `resources/views/admin/marketing_campaigns`, `campaign_deliveries` | middleware |

---

## 7. Proposed data model

All new tables live in the Campaign Email context (ADR 0001): no shared writes with the Reading flow. The only table owned by the Bundle Funnels context is the optional `funnel_product_index` (B4). [I] throughout.

### 7.1 Tables

**`campaign_links`** (one per campaign+product pairing, the thing the admin pastes). Unchanged from revision 1.

| Column | Type / note |
|---|---|
| `id` | pk |
| `campaign_product_id` | fk, unique |
| `token` | string(16) unique, opaque, never reused |
| `status` | `active` / `revoked` |
| `product_handle` | string, snapshot for URL building |
| `landing_variant_id` | nullable bigint |
| `created_at`, `revoked_at` | |

The Evergreen campaign never gets links.

**`campaign_clicks`** (append-only ledger). Unchanged from revision 1.

| Column | Note |
|---|---|
| `id`, `occurred_at` (index) | |
| `campaign_link_id` | fk, index |
| `campaign_status_at_click` | enum, so a later pause does not invalidate earlier evidence (I-6) |
| `visitor_id` | string(40), nullable, index (client-generated, not PII by itself) |
| `ip_hash`, `ua_hash` | salted hash, for bot filtering only; 30-day retention |
| `consent_state` | enum: granted / declined / unknown |
| `landing_path`, `utm_json` | for reporting |
| `cart_token` | nullable, index; set when the stamp call reports it **[v5: consumed by tier T2L, BR-13]** |
| `source` | `pdp_beacon` |

Index: `(visitor_id, occurred_at)`, `(cart_token)`.

**`order_attributions`** (replaces rev-1 `order_attribution_decisions`; **per order**, append-only, versioned)

| Column | Note |
|---|---|
| `id`, `shopify_order_id` (index) | |
| `state` | `attributed` / `inferred` / `unattributed` / `invalid` / `multi` |
| `evidence` | json list of `{campaign_id, link_id, product_hint, tier, clicked_at, resolved_by_recency?}`; frozen |
| `tiers` | json, which of T1-T5 contributed |
| `resolver_version` | int |
| `superseded_by` | nullable fk |
| `decided_at` | |

Unique: `(shopify_order_id, resolver_version)`.

**`order_unit_plans`** (new; the derivation plan, stored once per order, I-7)

| Column | Note |
|---|---|
| `shopify_order_id` | unique |
| `plan` | json: per line `{line_item_id, product_id, group_id, classification: line_unit / covered / skipped_non_vip / reading_flow / ambiguous, unit_key}` and per group `{group_id, parent_product_id, mode_used}`. **(rev 3)** The per-line `classification` **is the routing snapshot**: it records the class decided at order time (VIP campaign-flow, reading flow, ambiguous, other) and is never re-derived from the product's current state (5.2.10). |
| `derived_at`, `registry_snapshot_at` | |
| `late_classified` | bool |

**`campaign_deliveries`** (change, not new)

| Add / change | Note |
|---|---|
| `unit_key` | string, indexed: **[v5: BR-36]** `product:{product_id}` for plain units, `group:{id}` for opt-in parent units; legacy rows keep `line:{id}` |
| `unit_kind` | `line` / `bundle_parent` |
| `shopify_line_item_group_id` | nullable |
| `shopify_product_id` | denormalised, the unit's product |
| `quantity` | unsigned int |
| `attributed_campaign_id` | nullable fk, `nullOnDelete`, plus `attributed_campaign_key` string snapshot |
| `attribution_basis` | enum `explicit_click` / `linked_click` / `ambient` / `none` |
| `order_attribution_id` | nullable fk |
| `campaign_product_id` | **kept**; now means "the template pairing selected at claim" (null while unresolved). Evergreen pairing when `template_source = product_default` |
| `template_source` | enum `campaign_specific` / `product_default`, nullable (**[v5: `generic_default` removed, BR-43]**) |
| `template_resolved_at` | timestamp |
| `held_reason` | nullable string |
| `released_at` | nullable |
| `status` | adds `pending_template`, `pending_resolution`, `covered` |
| Unique | replace unique `shopify_line_item_id` with unique `(shopify_order_id, unit_key)`; `shopify_line_item_id` becomes nullable (parent units) after backfill `unit_key = "line:{id}"` |

**`delivery_unit_lines`** (new; required now): `delivery_id`, `shopify_line_item_id`, `role` (`covered_vip` / `passenger_non_vip`). Fulfilment and refund arithmetic for parent units use `covered_vip` only (5.2.8). **[v5: BR-42, BR-59; in default `components` mode there are no `covered_vip` rows.]**

**`marketing_campaigns`** (change): add `kind` (`campaign` / `evergreen`), `attribution_ttl_days` nullable, `link_mode` (`pdp` / `legacy_checkout`), `starts_at` / `ends_at` optional, `fallback_policy` (`default` / `hold`, 5.8 #2) **[v5: not offered in v1, BR-47]**. One seeded Evergreen row.

**Product defaults storage (rev 3, recommended Option A of 5.2.4).** No new table: the Evergreen campaign's `campaign_products` rows (one per VIP campaign-flow product; body in `campaign_product_responses`; optional `prompt_template`, `formatting_contract`, `email_subject`, `model`, `max_tokens`; frame fields seeded once from the `UnlistedProduct` frame defaults) **are** the product defaults. They must be created and authored; nothing exists to migrate (Q19). Fall-back storage if Evergreen leaks: `vip_product_defaults` (5.2.4 Option B). Companion auto-link (5.2.4, off by default) would insert ordinary `campaign_products` rows under a real campaign, so it adds no schema.

**`unlisted_products`** (change): add `handle` (Shopify-owned, refreshed by `UnlistedProductSyncService`), `bundle_delivery_mode` nullable (`parent` / `components`, 5.2.3; **[v5: null means `components`, BR-41]**). Widen the sync (B3).

**`campaign_coverage_findings`** (new; derived, recomputable, I-8)

| Column | Note |
|---|---|
| `id`, `type` | `missing_template`, `default_only`, `companion_unlinked`, `ambiguous_registration`, `vip_lost`, `broad_funnel`, `held_overdue`, ... Rev 3: every finding concerns a VIP campaign-flow product; no finding type exists for other products (5.2.10). Status vocabulary behind `missing_template` / `default_only`: `campaign_specific` / `product_default` / `MISSING`. |
| `campaign_id` nullable, `shopify_product_id`, `via_type` (`funnel`/`bundle`/`direct`), `via_id` | unique key `(type, campaign_id, shopify_product_id, via_type, via_id)` |
| `severity` | `critical` / `high` / `medium` / `info` |
| `status`, `first_seen_at`, `last_seen_at`, `resolved_at`, `acknowledged_by`, `acknowledged_at` | |

**`funnel_product_index`** (new, Funnels context, optional B4): `funnel_id`, `product_id` (numeric), `variant_id` nullable, `role` (`item` / `trigger`). Maintained in `FunnelService::save`/`saveDraft`, rebuilt by the audit.

**`funnel_order_lines`** (new, optional B8). See 5.7.

**(rev 4) Additions for N units per order**

| Table | Add / change |
|---|---|
| `campaign_deliveries` | `unit_key` is `product:{product_id}` for plain units (5.9.6); add `unit_seq` smallint (stagger and display order), `customer_email_normalised` (lower-cased, trimmed; for the per-customer gap), index `(customer_email_normalised, sent_at)` and `(status, scheduled_at)` if not present; `held_reason` unchanged |
| `delivery_unit_lines` | add role `duplicate_same_product`; unique `(delivery_id, shopify_line_item_id)`; index on `shopify_line_item_id` for refund mapping (5.9.8) |
| `campaign_order_summaries` (new, optional cache) | `shopify_order_id` unique, `unit_count`, `sent_count`, `held_count`, `failed_count`, `status` (`none`, `scheduled`, `held_missing_template`, `partially_sent`, `all_sent`, `needs_attention`, 5.9.7), `updated_at`. Derived and recomputable (I-8); the aggregate is also computable on the fly with one `GROUP BY` |
| `order_unit_plans.plan` | per line adds `unit_seq` and the `product:{id}` key; size about 150-250 bytes per line [I] |
| Config | `delivery.dedupe_same_product` (true), `delivery.stagger_minutes` (10), `delivery.per_customer_min_gap_minutes` (5), `delivery.digest.threshold` (off), `delivery.max_units_warn` (30) |

### 7.2 State machines

Attribution (per order evidence): `unattributed -> inferred -> attributed` as T3/T4/admin evidence arrives; `multi` when more than one campaign is evidenced; `invalid` is diagnostic only. **No attribution state blocks a delivery.**

Delivery (per unit): see 5.2.7. Fulfilment stays a separate flag (`fulfilled_at`, `fulfillment_error`).

### 7.3 Endpoints and jobs

| Endpoint / job | Purpose | Auth |
|---|---|---|
| `POST /api/bundle-app/proxy/click` | Write click ledger | App proxy signature (existing `VerifyAppProxySignature`) + throttle |
| `POST /api/bundle-app/proxy/pixel-echo` | T3 echo from web pixel | App proxy signature; note pixel requests may not pass through the proxy, in which case an HMAC'd direct endpoint is needed [U] |
| Existing `webhook/order-paid-campaign`, `updated`, `cancelled` | Unchanged routes; handler rebuilt around registry + units | **Make HMAC mandatory** |
| `DeriveDeliveryUnitsJob` / handler step | Classify lines, resolve native groups (GraphQL when needed), store plan | queue `campaign-emails` |
| `ResolveCampaignAttributionJob` | Deferred T3/T4 resolution before first claim | queue `campaign-emails` |
| `ReleaseHeldDeliveriesJob` / `campaign-emails:release-held` | Re-resolve `pending_template` units | 5.6.6 |
| `campaign-emails:audit-coverage`, `late-classify`, `audit-held`, `reconcile-orders`, unit-less VIP audit | 5.6.6 | scheduler |
| `PruneCampaignClicksCommand` | Retention | |
| `PostKlaviyoDeliveryEventJob` | Optional mirror | uses `unique_id` |
| New (optional) `webhook/fulfillment-events-campaign` | Carrier delivered stamp (only if Q3 = physical) | HMAC |

### 7.4 Idempotency, security, observability

- **Idempotency:** inbox dedup per endpoint + webhook id (existing); unit key `(order, unit_key)` unique plus a stored plan; order attribution unique `(order, resolver_version)`; coverage findings unique key; Klaviyo events use `unique_id`; click beacon is idempotent per `(visitor_id, token, minute bucket)`; release job is idempotent (state transition guarded by status).
- **Security:** mandatory webhook HMAC (raw body, constant-time); app proxy signature verify; token regex whitelist; no PII in the click ledger beyond hashed IP/UA; email not stored in ledger (join to order at decision time); admin routes unchanged; Klaviyo API key scope minimal (`events:read`, `events:write`). Never accept `campaign_key` from the client as authority: only tokens that resolve server-side. A forged token can no longer *trigger* a delivery (eligibility is product-level); it can only select a variant for an actually paid order.
- **PII/retention:** hashed IP/UA 30 days; attribution evidence json contains order email only via order id reference.
- **Observability:** per-tier counters (T1..T5 share), unattributed rate, `template_source` mix (campaign_specific / product_default / generic / held), held count and oldest age, `pending_resolution` count, registry live-lookup count, unit-less VIP audit result, conflict (`multi`) count, time-from-click-to-order histogram, token-miss count, scheduler health (existing `email-automation:health`), alert when click beacons drop to zero while Klaviyo sends are active (theme drift detector).

### 7.5 Admin panel changes

- Campaign page shows per product: **PDP link** (`https://{store}/products/{handle}?vc={token}`), copy button, status, **template status**, and the **coverage table** (5.6.4). Hide the legacy checkout link unless `link_mode=legacy_checkout`.
- Admin instruction for Klaviyo: paste the PDP link into the button for that product; leave Klaviyo UTM tracking on (reporting). **One button, one product link; the same token is reused by every recipient** (Klaviyo cannot supply per-recipient values).
- New **"Product defaults"** page: every VIP campaign-flow product with default-body status (`campaign_specific` rows are shown per campaign elsewhere; here `product_default` / `MISSING`), reusing the existing editor, preview and test send (Evergreen pairing). Rev 3: this page is where existing VIP products get their first default body, so add a work-list filter ("MISSING only"), bulk "generate draft" through the existing AI flow, and a review state before a default counts as authored. Non-campaign-flow products are not listed.
- New queues: **Needs template** (held), **Coverage findings**, **Unattributed and multi** (with hints: ledger clicks near the order, Klaviyo-click candidates, `landing_site`, UTMs, discount codes; ADR 0005 repair extended).
- Delivery list gets `template_source`, `attribution_basis`, `unit_kind` and a `covered` filter.
- Link / activate / unlink / delete actions follow the decision table (5.6.3).
- Native bundle parent products get the `bundle_delivery_mode` switch.

### 7.6 Edge-case matrix

| Case | Expected behaviour |
|---|---|
| Consent declined | Server-side click beacon still recorded (subject to Q6); no local storage and no pixel echo; T4 or admin repair covers variant selection; **delivery unaffected** |
| Cookies/storage cleared or Safari idle > 7 days | Cart attribute may still hold the token if the cart survived; otherwise T4; otherwise default body |
| Cross-device (email on phone, buy on desktop) | T1 absent; T4 matches on email if click tracking is recorded for that recipient [V-help: it can be off]; `inferred`; else default body |
| Shop Pay / Buy it now | Attributes not supported [V-help]; accelerated buttons are **not** hidden in v1 **[v5: BR-10; rev 1-4 hid them]**; T3, T4 and the default body cover the loss. **Email still sent** |
| Draft order or POS | No cart context; `unattributed`; VIP lines still get units and default bodies; admin can attach a campaign |
| Order edit (items added later) | Plan is per order at paid time; later plain VIP lines picked up by reconcile; bundles cannot be added on edit [V-help] |
| Refund / cancel | Per unit (5.2.8); sent stays sent |
| Split fulfilment, multiple shipments | Middleware fulfils its own units' lines only |
| Partial refund of a parent unit | `partial_refund` recorded, email still owed for the others |
| Webhook duplicate | Inbox dedup; unit key unique |
| Webhook out of order (`updated`/`cancelled` before `paid`) | Existing throw-and-retry (`CampaignOrderUpdatedHandler.php:76`), now guarded by the **registry** |
| Webhook lost | Reconcile command by `updated_at` (best practice [V]) |
| Product removed or unpublished after click | PDP 404 for new customers; existing orders fine; admin finding |
| Klaviyo down or key revoked | T4 skipped, evidence stays `unattributed`, alert; scheduling not blocked; default body |
| Customer clicks two campaigns for same product | Most recent wins at selection; both kept in the ledger and the `evidence` list; `resolved_by_recency` **[v5: BR-05, BR-13: the ledger is a tier (T2L) and the cart attribute carries a list, not one token per product]** |
| Token revoked or campaign inactive after click | Earlier evidence stays valid inside the TTL (I-6); new clicks record nothing usable |
| Bot or link-scanner click | Ledger row exists; hash flags it; clicks alone never create deliveries, only an order does |
| Klaviyo UTM params added to the PDP URL | Ignored by the resolver (reporting only) |
| Forged `vc` token | Unknown: ignored. Known: selects a variant for a paid order; cannot create a delivery |
| VIP product with no template anywhere | `pending_template`; released when a body exists; escalates near due date |
| Native group parent unresolved | `pending_resolution`; retried; components fallback with finding |
| Product tagged VIP after the order but before sync | Live lookup for unknown ids at order time (this is the fix). The late-classify sweep inside 48 h only covers lines whose live lookup was inconclusive. Rev 3: a successfully classified non-VIP line is final, so tagging VIP afterwards does not retro-deliver (5.2.10) |
| **(rev 3)** Product changes class (gets/loses `vip`, or gains/loses an automation-enabled Reading row) after orders exist | Class is snapshotted per order in `order_unit_plans`; earlier orders keep their class, later orders use the new one (5.2.10) |
| **(rev 3)** Funnel or bundle contains normal readings or other non-campaign-flow products | Never blocked, warned about, or listed; handled by their own flow (R-SCOPE) |
| Campaign deleted with in-flight deliveries | Blocked (5.6.3 row 7) |
| Body deleted with units pointing at it | CONFIRM; units re-resolve to default or hold |

---

## 8. Reuse versus rebuild verdict

| Existing piece | Verdict | Notes |
|---|---|---|
| `CampaignLinkGenerator` | **Rebuild** (keep old method behind `link_mode=legacy_checkout`) | New PDP link from `campaign_links.token` + product handle |
| `marketing_campaigns`, `campaign_products`, `campaign_product_responses` | **Reuse** | Add small columns; Evergreen row for product defaults. Rev 3: `campaign_product_responses` is the **only** place a reading body exists today, so the Evergreen rows must be created and authored (nothing to migrate) |
| `UnlistedProduct` frame fields (`header_image`, `email_content`, `email_footer`) and the prefill form | **Reuse as prefill and seed source only** | Not a default body and not applied at send time (`_form.blade.php:28-30`); seed the Evergreen frame from them once. Do not add a body here (5.2.4 Option C) |
| `CampaignEmailMail` built-in default intro/footer (`:75-98`) | **Reuse** | Covers the frame only. There is no built-in body, so the body needs the template chain |
| `EmailReadingProduct`, `EmailReadingMail`, `ReadingOrderPaidHandler` | **Do not reuse as a fallback; leave untouched** | Per-customer `ai_response` from the customer's answers, no static body (ADR 0001). Also the discriminator for the scoping rule: an automation-enabled `EmailReadingProduct` row takes a product out of the campaign-flow class |
| `campaign_deliveries` + `CampaignDeliveryLifecycle` + scheduler + send job + fulfilment job | **Reuse, extend**: unit key, three new states, template resolver before claim, fulfilment by `covered_vip` lines | Highest-value, hardest-won code (ADR 0023). `cancelForOrder` (`:185-198`) and the send job's no-response branch (`SendCampaignEmailJob.php:68-76`, today a hard failure) change |
| `WebhookInbox`, `ProcessShopifyWebhookEventJob`, `shopify_webhook_events` | **Reuse** | Shared infra |
| `CampaignOrderPaidHandler` | **Rebuild around registry classification, unit derivation and evidence; keep the surrounding behaviour** (schedule, same-day, test allowlist) | The `campaign_products` pre-filter (`:75-81`) and `resolvePairing` (`:213-246`, including the hard "no response generated for pairing" failure at `:241-243`) are replaced; the loop becomes per-unit |
| `CampaignOrderUpdatedHandler`, `CampaignOrderCancelledHandler` | **Adapt** | Registry-based guards (`...Cancelled:83`, `...Updated:69`); group-aware refund mapping |
| `VerifyShopifyWebhookHmac` | **Reuse, flip default to enforced** | |
| Admin attribution-failure repair (ADR 0005) | **Reuse and extend** | Failure is now rare (ambiguous registration, permanent send error); adds held, findings and `multi` queues |
| `UnlistedProductSyncService` | **Extend** | Store `handle`; widen to `tag:vip` any status (B3); refresh on `products/update` (B10) |
| `CampaignProductController` (store/destroy/respond) | **Adapt** | Decision-table guards (5.6.3) and events (5.6.5) |
| `FunnelTrackingService`, app proxy, `VerifyAppProxySignature` | **Reuse** | Click beacon rides the same proxy |
| `FunnelService`, `FunnelSyncService`, `FunnelApiController` | **Adapt lightly** | Events, index, wizard warnings (B4-B6); no behavioural change to funnels |
| `ShippingScheduleResolver` | **Reuse unchanged** | |
| ADR 0002 | **Amend via new ADR** | Do not edit in place. New ADR also for the Campaign -> Funnels read dependency |

Whole-system rebuild is **not justified**: the failures are in link, capture, attribution and the eligibility coupling. Rebuilding the delivery engine would re-introduce the problems ADR 0023 fixed (stale delayed jobs, lost events). The user is willing to discard the current flow; the evidence says the engine is the part worth keeping.

### 8.1 Migration and cutover

1. Ship schema additions, the registry classification and the resolver in shadow mode: the new path runs beside the old handler, writes `order_unit_plans` and attributions, creates no deliveries. Diff against current behaviour for legacy links. **Specifically count lines that the old handler ignored but the new path would deliver** (the P2 population) before turning delivery on. Rev 3: this population also includes any normal-looking product that carries the `vip` tag but has no automation-enabled Reading row (today ignored by both handlers); under the scoping rule it becomes a campaign-flow product, so review the list with Scott before enabling.
2. Accept **both** `_campaign_key` (legacy) and `_vc` for the whole transition. Legacy campaigns already in Klaviyo keep working.
3. Backfill `unit_key = "line:{shopify_line_item_id}"` on existing deliveries; swap the unique index.
4. **Seed defaults before enabling**: create the Evergreen campaign and a default body for each active VIP campaign-flow product (launch gate, 5.8 #5). Rev 3: **no product default exists anywhere in the code today**, so there is nothing to copy. Seed the frame from each product's `UnlistedProduct` defaults; the body must be authored (AI draft through the existing generate flow plus review, or written by hand, Q19). Use the shadow-mode list (step 1) as the work list.
5. Turn on `link_mode=pdp` per campaign, starting with a test allowlist (`campaign_email.test_emails` already exists).
6. After N campaigns, hide the legacy link in the admin by default; keep the generator for rollback.
7. Rollback: set campaigns back to `link_mode=legacy_checkout`; the resolver still honours `_campaign_key`; `attribution.enabled=false` falls back to the legacy handler path.

---

## 9. Roadmap, sizing and risks

Sizes are rough engineer-weeks [I], one engineer familiar with the codebase. Revision 2 adds the unit model, template chain and guardrails; it removes nothing from the rev-1 plan except the per-unit attribution decision.

| Phase | Scope | Size | Gate / risk |
|---|---|---|---|
| 0. Dev-store spikes | Section 10 tests: cart attribute to `note_attributes`, native bundle payload (group, parent, `line_item_groups` fields), property behaviour, accelerated checkout, webhook version, Klaviyo `vc` preservation and Clicked Email properties, component fulfilment | 0.5-1 | Everything below depends on results; **do first** |
| 1. Decisions | Q2-Q12, Q14-Q20 answered (rev 3: Q1 and Q13 are closed; **Q19, who authors default bodies, blocks phases 5 and 8**); amending ADRs (attribution, Campaign -> Funnels dependency) | 0.5 | Stakeholders |
| 2. Model and ledger | Migrations (links, clicks, attributions, unit plans, delivery columns, Evergreen), handle sync, proxy click endpoint, tests | 1.5 | Low |
| 3. Storefront capture | App embed + stamping + accelerated-button handling + pixel echo + funnel widget B1/B2 (other repo) | 2 | Theme drift, consent decision (Q6) |
| 4. Registry, unit derivation, template resolver | Registry widening (B3), classification (VIP campaign-flow vs reading flow vs other, snapshotted per order), native group resolution, plan storage, resolver (campaign/**product default, new build**/generic/hold), lifecycle states, handler rebuild (replaces the hard missing-body failures, `CampaignOrderPaidHandler.php:241-243`, `SendCampaignEmailJob.php:68-76`), updated/cancelled adaptation, shadow mode | 4 (rev 2: 3.5; +0.5 because the product-default step has to be created, not merely resolved) | Highest-risk code; shadow mode and the old-vs-new diff mitigate |
| 5. Attribution tiers + admin queues | Evidence resolver T1/T2, deferred T3/T4, Klaviyo read client, unattributed/multi/held queues, Product defaults page with bulk draft, MISSING work list and review state; **Evergreen seeding and authoring of default bodies for existing VIP campaign-flow products (content work by Scott, plus about 0.5 engineering for the bulk-draft tooling)** | 3 (rev 2: 2.5) | Klaviyo property uncertainty [U]; **authoring effort is not engineering and gates phase 8 (Q19)** |
| 6. Guardrails | Events, `FunnelCatalogReader` + index, wizard warnings, coverage service and findings (campaign-flow members only), decision-table enforcement, audits, release-held, late-classify (inconclusive lookups only) | 2.5 | Funnel integration is read-only; low |
| 7. Observability, reconciliation, HMAC enforcement | Counters, alerts, reconcile command, unit-less VIP audit | 1 | Low |
| 8. Pilot and cutover | Allowlist, one campaign, compare Klaviyo vs middleware attribution, check `template_source` mix | 1 | Real traffic |
| 9. Optional | Klaviyo mirror event, carrier-delivered stamp, campaign-specific discount, `funnel_order_lines`, item upsert, **companion auto-link (5.2.4, off by default, about 0.5, Q20)** | 1-2 | Only on Q3/Q5/Q20 |

Total about 16-19 engineer-weeks including the storefront repo (rev 2: 15-18; rev 1: 12-15), front-loaded risk in phases 0, 3, 4. **[v5 note: the phase rows are rev 3 values; the rev 4 delta (9.2) lifts the total to about 17.5-21 as stated there; the v5 rules are not re-estimated and this section is historical sizing, not a plan.]** The rev 3 increase is the product-default build (+1 across phases 4 and 5); the content authoring of default bodies is **outside** this estimate.

Top risks: (1) **registry blind spots** now gate delivery (5.8 #1); (2) storefront drift or inactive app embed after a theme switch [V], now affecting variant only; (3) accelerated checkout loses attributes [V-help], variant only; (4) Klaviyo fields for T4 differ from assumption [U] and click tracking can be off per recipient [V-help]; (5) native bundle parent resolution and property behaviour [LEAD]; (6) legal position on storage consent [U]; (7) webhook API version of the existing subscriptions unknown (must be >= 2025-01 for group ids [V], >= 2025-10 for the `line_item_groups` mapping per staff [LEAD]); (8) repo pins Shopify `2025-10` which Shopify lists as unsupported and Klaviyo revision `2025-04-15` nearing retirement: schedule the bump independently [V].

### 9.1 Testing strategy (what, not code)

- Unit: token generation/format and revocation; **registry classification** (reading flow, ambiguous, VIP, other); **unit derivation truth table** (every row of 5.2.3 and every scenario in 5.2.9); **template chain** (each step and hold); campaign selection among evidence (5.2.5, including recency tie); state-transition guards; URL builder.
- Feature: webhook payload fixtures for plain lines, Funnel lines (P1 linked + P2 unlinked is the headline test), native bundle (group lines, parent absent, `line_item_groups` populated or not), mixed cart (VIP + non-VIP), two campaigns, legacy `_campaign_key`, no evidence, refunds of a parent-unit component (full and partial), quantity 2, out-of-order events, duplicate delivery; decision-table actions (block / confirm / warn) for link, unlink, delete, activate.
- **(rev 3) Scope tests:** funnel with a normal reading or other non-campaign-flow product as P2 (no warning, no finding, no block, funnel save unchanged); neither / one / both members campaign-flow (5.2.10 table); ambiguous product blocked only at its own link action; a product whose class changes after orders exist (tag added, tag removed, Reading automation row added) keeps the old class for old orders and uses the new one for new orders; late-classify never reclassifies a successfully classified line.
- **(rev 3) Product-default tests:** chain with campaign body, product default only, generic only, nothing (held, never `failed`); missing body at claim time and at send time releases to `pending_template` instead of today's `failed`; default authored later releases held units; companion auto-link (flag on) creates rows only under the campaign side and only for campaign-flow companions with a default.
- **(rev 4) N-line fixtures (recorded or synthesised from recorded shapes):** N = 3, N = 5 (the owner's mix, 5.9.2, plus a sixth), N = 10, and boundaries: funnel cap 20, native bundle cap 30, and one order with 2 groups plus 3 plain lines. Cases: all VIP; k of N VIP for k = 0, 1, N - 1, N; mixed linkage (2 linked C1, 1 linked D, 1 unlinked, 1 non-VIP, 1 Reading-flow); duplicates of the same product on two lines and in two funnels (one unit, one email); quantity > 1 per item; refund of 1 item among N and of several in one refund; one held unit among N must not delay siblings; unit failure does not change sibling states; aggregate status truth table (every row of 5.9.7); stagger offsets and the per-customer gap (N emails to one customer are spaced; two orders minutes apart are spaced); aggregated admin alert (one per order); replay of the same webhook with N lines (no new units); order edit adding a line of an existing product (member added, no second unit).
- **(rev 4) N guardrail tests:** coverage report and funnel advisor for a funnel with N = 10 members of which k are campaign-flow (lists all k, none of the other N - k); warning text summary plus capped lines; **query-count test** (the number of queries is constant in N); adding a 3rd and 4th item later (diff by product ids, recomputed against every campaign linked to any member); metafield size monitor (synthetic 20-item x many-funnel config near 128 KB); native-mode discount group count warning.
- Concurrency: replay + late-classify sweep + release job racing on the same unit (unique key and stored plan hold).
- Late-binding: scenario tests for i-ix of 5.6.2 as end-to-end feature tests (link P2 after order and before claim; delete default body; pause campaign).
- Contract: recorded real payloads from the dev store captured in section 10 become fixtures (do not hand-write them).
- Shadow-mode diff test: new path vs old handler on historical `shopify_webhook_events` payloads; report newly delivered lines.
- End-to-end in a dev store: Klaviyo test send with the PDP link, Safari and Chrome, consent accept/decline, Shop Pay, add-to-cart-then-return-later, two devices, funnel "Add & Go to cart".
- Non-functional: beacon endpoint throttle and bot filtering; scheduler health unchanged; held-release does not burst the mailer.

### 9.2 Effort delta for N (rev 4)

| Item | Phase | Delta (engineer-weeks, [I]) |
|---|---|---|
| Product-level unit key, member lines, merge on replay (5.9.6) | 4 | +0.25 |
| Stagger and per-customer gap in the dispatcher, `unit_seq`, indexes (5.9.9) | 4 | +0.5 |
| Derived order aggregate, summary column, admin headline (5.9.7) | 5 | +0.25 |
| Aggregated admin alerts, debounce (5.9.9) | 5 | +0.25 |
| List-based advisor, grouped report and warning text, query-count test (5.9.10) | 6 | +0.25 |
| N-aware late-edit diff (5.9.5) and metafield size / discount-group monitors (5.9.12) | 6 | +0.25 |
| N fixtures and boundary tests (9.1) | 4-7 | +0.25 |
| Dev-store checks #13-#15 | 0 | +0.25 |

Total about **+1.5-2 engineer-weeks**, so the overall estimate becomes about 17.5-21 engineer-weeks (rev 3: 16-19), excluding content authoring. The widget side (stamping N lines in one request, tested at N = 20) is inside phase 3.

### 9.3 Rollout and feature flags

- Config flags in `config/campaign_email.php` namespace: `attribution.enabled`, `attribution.shadow`, `attribution.tiers.t3`, `.t4`, `link_mode` default per campaign, `delivery.product_level` (new path vs legacy), `delivery.generic_default.enabled` (**[v5: removed, BR-43]**), `delivery.autolink_companions.enabled` (rev 3, default `false`), `delivery.fallback_policy` default (**[v5: not offered in v1, BR-47]**), `delivery.late_classify.window_hours`, `delivery.held.escalate_hours`, `hide_accelerated_buttons` (**[v5: default off, BR-10]**).
- Order: shadow on -> new path authoritative for allowlisted emails -> per-campaign `pdp` -> default.
- Kill switch: `attribution.enabled=false` and `delivery.product_level=false` fall back to the legacy handler path.

---

## 10. Dev-store verification checklist (before building)

Items marked **(rev 2)** are new or narrowed. Each lists what closes the [U]. **[v5: this checklist is superseded by experiments E-1 to E-7 and confirmations C-1 to C-13 in V5-4.2. Mapping: #1 and #3 to E-3; #2, #7 and #10 to E-2 (#10 also E-3); #4 to C-6; #5 to E-1; #6 to E-4; #8 to C-2; #9 to C-1; #11 to C-7 and C-8; #12 is the shadow-mode exit, BR-82; #13 to #15 to E-6 (#13 also E-2).]**

1. Set `_vc` via `/cart/update.js` on an empty cart; reload; complete a test order; confirm `note_attributes` in the `orders/paid` payload. Repeat with `__vc` (private) and confirm the write path works and the value is visible on the admin order page. [U webhook field; V that private attributes reach the order] **(rev 2, narrowed)**
2. **(rev 2, expanded)** Create (a) a Funnel offer P1 + P2 and (b) a native fixed bundle of four products (3 VIP + 1 non-VIP) with `properties[_vc]` on the add. For each, capture the `orders/create` **and** `orders/paid` payloads on subscription API 2026-10: is there a parent line (staff say no)? what are `sales_line_item_group_id` and the **fields of `line_item_groups[]`** (does it carry `product_id`/`variant_id`, or is GraphQL `lineItemGroup { id productId }` required)? do components carry the property? Also query `productVariant(id: P1){requiresComponents productVariantComponents(first:10){nodes{productVariant{id}}}}` to settle whether the PDP product P1 is itself a native bundle. [U]
3. Check out with Shop Pay and "Buy it now" on the PDP with a populated attribute and property; record what survives. [U for properties; attributes documented unsupported] Confirm that the funnel's "Add & Go to cart" path never uses accelerated buttons.
4. Confirm the subscription API version of the existing campaign webhooks (>= 2025-01; >= 2025-10 for the group mapping). [U]
5. Send a real Klaviyo test campaign with the PDP link: confirm the `vc` param **survives link tracking** and is not duplicated (the Klaviyo docs do not say), record the UTM values appended, test `{{ email_message.id }}`. Also send to a profile whose click-tracking consent is revoked and confirm no Clicked Email event. [U] **(rev 2)**
6. In Klaviyo, inspect a real `Clicked Email` event (properties; is a URL present?) and a `Placed Order` event; test `GET /api/events` filtering by profile and metric and confirm Clicked Email is not an aggregate-only event after the October 2026 change. [U] **(rev 2)**
7. Fulfil **one component line** of a native bundle via `fulfillmentCreate` (leaving the non-VIP component open) and a Funnel line; confirm fulfilment orders behave and the order shows partially fulfilled. [U] **(rev 2, matters for parent-unit fulfilment)**
8. Confirm the `cart` cookie lifetime and attribute persistence with an idle cart for 8 days in Safari. [U, conflicting sources]
9. Fetch `customerJourneySummary` for the test order immediately and after 15 minutes to see `ready`. [V-field, U-timing]
10. **(rev 2)** Inspect the bundle-app function repo: does the Cart Transform or Discount Function touch `_`-prefixed line properties; is any `lineExpand` registered for funnel lines? Does a fixed bundle created with `productVariantRelationshipBulkUpdate` expand at checkout without a registered Cart Transform? [U]
11. **(rev 2)** Registry: confirm a `vip`-tagged **ACTIVE** product is absent from `unlisted_products` after a sync; confirm a `products/update` webhook payload carries `tags` on the subscription version in use (needed for B10). [U]
12. **(rev 2)** Order a P1 + P2 funnel pair and a P1 + non-VIP pair in the dev store with the new path in shadow mode; confirm P2 is classified and would be delivered. Then delete the (C1, P1) link before the claim to check the unlink guard and the default fallback.

13. **(rev 4, N)** Place one order with **N = 3, 5, 10 and the cap (20 funnel items; a 30-component native bundle)** through the new path in shadow mode: confirm one unit per product, staggered `scheduled_at`, the aggregate status, and that fulfilling several units leaves the order partially fulfilled without error. Fulfil individual lines in a many-line order and, if possible, a 30-component native bundle, to learn Shopify's behaviour and any per-order fulfilment limit. [U]
14. **(rev 4, N)** Storefront at N: in the other repo (widget and Discount Function), confirm the offer UI renders N = 3 to 20 items, how the lines are added (one `add.js` with an `items` array or N calls), that every line receives `_vc`, `_zb_funnel`, `_zb_group`, `_zb_role`, that the cart attribute map stays small, and that the Function discount applies to the complete bundle at N > 2 (and with a `none`-discount item among them). Add 20 lines to a cart and check cart and checkout behave (the cart line cap is only a community report). In native mode, count the automatic discounts created for a 20-item funnel with distinct discount values. [U]
15. **(rev 4, N)** Overlap: the same product as an item in two active funnels, added in one session; confirm the lines, properties, discount outcome, `funnel_orders` rows (one per funnel) and that the campaign module produces one unit and one email (5.9.6). [U]

---

## 11. Sources

| URL | Used for |
|---|---|
| https://shopify.dev/docs/api/usage/versioning | Latest stable (2026-10), RC, support windows |
| https://shopify.dev/docs/apps/build/webhooks/subscribe/https | HMAC header, timeouts, retries |
| https://shopify.dev/docs/apps/build/webhooks/best-practices | Duplicates, ordering, reconciliation |
| https://shopify.dev/docs/api/admin-graphql/latest/enums/WebhookSubscriptionTopic | Topics (orders, fulfillments, fulfillment events) |
| https://shopify.dev/docs/api/admin-graphql/latest/objects/Order | customAttributes, deprecated fields, 60-day limit |
| https://shopify.dev/docs/api/admin-graphql/latest/objects/OrderAttribution | Channel-only attribution |
| https://shopify.dev/docs/api/admin-graphql/latest/objects/CustomerJourneySummary | Journey summary, ready |
| https://shopify.dev/docs/api/admin-graphql/latest/objects/CustomerVisit | UTM parameters on visits |
| https://shopify.dev/docs/api/admin-graphql/latest/objects/LineItemGroup | Bundle groups |
| https://shopify.dev/docs/api/admin-graphql/latest/enums/FulfillmentEventStatus | DELIVERED status |
| https://shopify.dev/docs/api/admin-graphql/latest/mutations/fulfillmentEventCreate | Event creation |
| https://shopify.dev/docs/api/admin-graphql/latest/mutations/fulfillmentCreate | notifyCustomer default, tracking optional |
| https://shopify.dev/docs/api/admin-rest/latest/resources/order | Webhook-shape fields, REST legacy |
| https://shopify.dev/docs/api/webhooks | Order payload fields |
| https://shopify.dev/changelog/trackingconsent-landingpage-origreferrer-cookies-will-no-longer-be-set | Removed cookies |
| https://shopify.dev/changelog/posts/update-in-orders-webhook-to-view-bundles-and-their-components | sales_line_item_group_id (2025-01) |
| https://shopify.dev/docs/api/ajax/reference/cart | Ajax cart attributes, properties, clear.js |
| https://www.shopify.com/legal/cookies | Cookie lifetimes |
| https://help.shopify.com/en/manual/online-store/dynamic-checkout/compatibility | Accelerated checkout vs cart attributes |
| https://help.shopify.com/en/manual/online-store/themes/dynamic-checkout | Buy it now behaviour |
| https://shopify.dev/docs/api/web-pixels-api/standard-events/checkout_completed | Pixel payload (attributes, properties, lineComponents) |
| https://shopify.dev/docs/api/web-pixels-api/pixel-privacy | Pixel consent gating |
| https://shopify.dev/docs/apps/build/online-store/theme-app-extensions/configuration | App embed blocks |
| https://shopify.dev/docs/apps/build/online-store/app-proxies/authenticate-app-proxies | App proxy signature |
| https://shopify.dev/docs/apps/build/online-store/app-proxies | Proxy header stripping |
| https://shopify.dev/docs/api/storefront/latest/objects/Cart | Storefront cart attributes |
| https://help.shopify.com/en/manual/discounts/managing-discount-codes | Discount links |
| https://shopify.dev/docs/api/checkout-ui-extensions | Plan constraints |
| https://shopify.dev/docs/api/checkout-ui-extensions/latest/target-apis/checkout-apis/attributes-api | applyAttributeChange deprecation, Apple/Google Pay |
| https://shopify.dev/docs/api/functions/latest/cart-transform | lineExpand/linesMerge/lineUpdate |
| https://shopify.dev/docs/apps/build/functions | Plus restriction on custom-app Functions |
| https://shopify.dev/docs/apps/build/product-merchandising/bundles | Bundle order representation |
| https://help.shopify.com/en/manual/products/bundles/shopify-bundles | Native bundles behaviour |
| https://help.shopify.com/en/manual/products/bundles/eligibility-and-considerations | Bundle limits |
| https://help.shopify.com/en/manual/shopify-flow/reference/triggers | Flow triggers (no delivered trigger) |
| https://help.shopify.com/en/manual/fulfillment/setup/order-status-page/order-tracking | Tracking and delivered status |
| https://shopify.dev/docs/api/usage/limits | Rate-limit model |
| https://shopify.dev/docs/apps/build/checkout/create-cart-permalinks | Cart permalinks legacy (via earlier note) |
| https://webkit.org/tracking-prevention/ | Safari ITP 7-day and 24-hour rules |
| https://help.klaviyo.com/hc/en-us/articles/115005247808 | UTM settings |
| https://help.klaviyo.com/hc/en-us/articles/360034666712 | `_kx`, `__kla_id`, lifetimes |
| https://help.klaviyo.com/hc/en-us/articles/115005084927 | Template tag families |
| https://developers.klaviyo.com/en/docs/django_message_design | Message design tags |
| https://help.klaviyo.com/hc/en-us/articles/115005080447 | Shopify metrics incl. Delivered Shipment |
| https://help.klaviyo.com/hc/en-us/articles/1260804504250 | Attribution model and windows |
| https://developers.klaviyo.com/en/reference/reporting_api_overview | Reporting API |
| https://developers.klaviyo.com/en/docs/supported_metrics_and_attributes | Filterable attributes |
| https://developers.klaviyo.com/en/reference/get_events | Events read |
| https://developers.klaviyo.com/en/reference/create_event | Events write, unique_id, backfill |
| https://developers.klaviyo.com/en/docs/rate_limits_and_error_handling | Rate tiers |
| https://developers.klaviyo.com/en/docs/changelog_ | Latest revision 2026-10-15 |
| https://developers.klaviyo.com/en/docs/api_versioning_and_deprecation_policy | Revision lifecycle |
| https://help.klaviyo.com/hc/en-us/articles/360003165732 ; https://help.klaviyo.com/hc/en-us/articles/26024442679835 | Transactional flow emails |
| https://help.klaviyo.com/hc/en-us/articles/115003885212 | Time delays |
| https://developers.klaviyo.com/en/docs/how_to_add_a_webhook_action_to_a_flow | Flow webhook action |
| https://developers.klaviyo.com/en/docs/webhooks_api_overview ; https://developers.klaviyo.com/en/docs/working_with_system_webhooks | System webhooks gating and signing |
| https://ico.org.uk/for-organisations/direct-marketing-and-privacy-and-electronic-communications/guidance-on-direct-marketing-using-electronic-mail/key-concepts-for-direct-marketing-using-electronic-mail/ | Service vs marketing message |
| https://ico.org.uk/for-organisations/direct-marketing-and-privacy-and-electronic-communications/guidance-on-the-use-of-storage-and-access-technologies/ | Storage/access exceptions (content only partly read) |
| https://shopify.dev/docs/apps/build/product-merchandising/bundles/add-variant-fixed-bundle | (rev 2) Variant fixed bundles: 30 components, single managing app, no nesting, `requiresComponents` |
| https://shopify.dev/docs/api/functions/latest/cart-transform | (rev 2, re-read, version 2026-10) `lineExpand` item attributes, no operation-level attributes |
| https://help.klaviyo.com/hc/en-us/articles/55300524901787 | (rev 2) Click tracking on/off levels, per-recipient consent |
| https://shopify.dev/docs/api/storefront/latest/mutations/cartLinesAdd | (rev 4) up to 250 lines per request |
| https://shopify.dev/docs/api/functions/latest/cart-transform | (rev 4, re-read) `lineExpand` max 150 expanded items, quantity max 2000 |
| https://shopify.dev/docs/apps/build/metafields/metafield-limits | (rev 4) `json` metafield 128 KB (pre-2026-04-01 exception), 25 per `metafieldsSet` |
| https://help.shopify.com/en/manual/products/bundles/eligibility-and-considerations | (rev 4, re-read) no nesting, component lines separate in split fulfilments and returns |
| https://shopify.dev/docs/apps/build/functions ; https://shopify.dev/docs/apps/build/discounts ; https://help.shopify.com/en/manual/discounts/discount-types | (rev 4) read for Function instruction limits and the automatic-discount cap: neither found |

**LEAD only (not evidence):** (rev 4) https://community.shopify.dev/t/500-line-items-wipes-cart/36536 ; https://community.shopify.com/t/getting-an-error-cart-error-your-cart-cant-contain-more-than-500-items/117425 (cart line cap reports) ; https://help.getklar.com/en/articles/7169107-url-parameters-for-klaviyo ; https://community.klaviyo.com/developer-group-64/campaign-and-flow-message-id-template-variable-16071 ; https://community.shopify.dev/t/adding-line-item-properties-to-products-affected-by-a-cart-transform-function/23180 ; https://marketinglaw.osborneclarke.com/advertising-regulation/new-exceptions-explained-in-ico-final-guidance-on-storage-and-access-technologies-could-online-advertising-be-next/ ; **(rev 2)** https://community.shopify.dev/t/nested-cart-lines-how-to-receive-parentrelationship-via-webhooks/26738 (staff statements on `line_item_groups`, parent absent for native bundles) ; https://community.shopify.dev/t/lineitemgroup-in-order-webhooks/21138 ; https://community.shopify.dev/t/bundle-line-item-properties-now-propagating-to-children-causing-merchant-issues/17348 (propagation shipped and reverted 2025-06, reported again 2026-02) ; https://community.shopify.dev/t/line-item-properties-lost-after-bundle-split-in-checkout-shopify-bundles-app/14723 ; https://community.shopify.dev/t/line-item-properties-missing-following-cart-transform-expand-operation/303

**Repo files read:** `CLAUDE.md`, `CONTEXT-MAP.md`, `docs/domain/campaign-email-automation/CONTEXT.md`, `docs/domain/bundle-funnels/CONTEXT.md`, `docs/domain/email-reading-automation/CONTEXT.md`, ADRs 0001, 0002, 0005, 0023, 0029, `docs/Campaign-Klaviyo-Integration-Enhancement-Research.md`, `docs/VIP-Campaign-Product-Page-Bundle-Attribution-Research.md`, and the code cited inline. **(rev 2)** Also read: `app/Services/Funnels/*`, `app/Services/Bundles/{BundleSyncService,BundleSetupService,BundleWebhookService,BundleOfferService,BundleCatalogService}.php`, `app/Http/Controllers/ShopifyApp/{FunnelApiController,ProxyController}.php`, `app/Http/Controllers/Bundles/BundleWebhookController.php`, `app/Models/Funnels/*`, `app/Models/Bundles/Bundle.php`, `routes/shopify-app.php`, `routes/bundles-webhooks.php`, `config/bundles.php`, `database/migrations/2026_10_19_100009_create_funnels_tables.php`, `app/Http/Controllers/Admin/{CampaignProductController,MarketingCampaignController}.php`, `app/Mail/CampaignEmailMail.php`, `app/Jobs/Campaign/*`, `app/Services/CampaignEmail/*`, `app/GraphQL/admin/products/list_unlisted.graphql`, `routes/console.php`. **Not available in this repo:** the storefront widget, theme blocks, web pixel and Shopify Functions (another repo).

**Rev 3 additions.** Repo files read and cited for the two new facts: `app/Models/UnlistedProduct.php`, `resources/views/admin/unlisted_products/_form.blade.php`, `app/Models/CampaignProduct.php`, `app/Mail/CampaignEmailMail.php`, `app/Mail/EmailReadingMail.php`, `app/Models/EmailReadingProduct.php`, `app/Services/CampaignEmail/Webhooks/CampaignOrderPaidHandler.php`, `app/Services/EmailReading/Webhooks/ReadingOrderPaidHandler.php`, `app/Jobs/Campaign/SendCampaignEmailJob.php`, `app/Services/CampaignEmail/UnlistedProductSyncService.php`, `app/Http/Controllers/Admin/CampaignProductController.php`. Line numbers were re-read on 2026-12-02. A grep of `app/` for `email_content` / `email_footer` found the `UnlistedProduct` frame read only by the admin catalog picker (`CampaignProductCatalogService.php:41-42`) and written back by `syncProductDefaults`; the send-time mails read the `CampaignProduct` / `EmailReadingProduct` instance, not `UnlistedProduct`. Not verified in rev 3: dynamic (non-literal) access to those columns, and the real Evergreen leakage cost into reports (design judgement [I]).

**Rev 4 additions (N products).** Repo files read for 2.8: `app/Http/Requests/ShopifyApp/{FunnelRequest,FunnelDraftRequest}.php`, `app/Services/Funnels/{FunnelService,FunnelSyncService,FunnelTrackingService}.php`, `app/Models/Funnels/FunnelItem.php`, `app/Services/Bundles/{BundleCatalogService,BundleSyncService,BundleSetupService}.php`, `app/Http/Requests/Bundles/BundleRequest.php`, `app/Models/Bundles/Bundle.php`, `config/bundles.php`, `config/campaign_email.php`, `app/Services/CampaignEmail/Webhooks/CampaignOrderPaidHandler.php`, `app/Services/CampaignEmail/CampaignDeliveryLifecycle.php`, `app/Jobs/Campaign/{SendCampaignEmailJob,MarkCampaignOrderFulfilledJob}.php`, funnel and bundle migrations. Not available in this repo: the storefront widget, theme blocks and Shopify Functions (including the Cart Transform, which is a registered no-op here, `BundleSetupService.php:85-95`).

**Not verified (rev 4, N):** widget and Discount Function behaviour at N > 2 and at the caps (other repo); cart line cap (community reports only); Function instruction and input limits; per-store automatic-discount cap (code comment "about 25"); order webhook payload size for many lines or groups; Shopify limit on fulfilments per order and fulfilling individual native-bundle component lines; whether the Scott Bundles app qualifies for the larger JSON metafield limit; the size estimates per item and per line (design estimates [I]); mailbox-provider tolerance of N emails to one recipient (the stagger is risk reduction, not a verified threshold); order-edit active line-item limit (number not found).

**Not verified (summary, revision 2):** webhook field name for cart attributes (`note_attributes` mapping sentence; the order does carry them, V); fields of `line_item_groups[]` in the webhook payload and whether the parent product id is included (staff statements only); line properties on native bundle components (behaviour unstable, never relied on); accelerated-checkout handling of line properties; whether Shopify expands a variant fixed bundle natively or needs a Cart Transform; fulfilment of an individual native-bundle component line; whether the P1 PDP product is itself a native bundle; `orders/create` vs `orders/paid` ordering and duplicate semantics; Klaviyo default `utm_campaign`/`utm_id`, `email_message.id`, preservation of the `vc` query parameter through click tracking, Clicked Email and Placed Order property names and whether Clicked Email is aggregate-only; whether pixel requests can use the app proxy; `cart` cookie real lifetime and cart expiry; legal position on storage consent; subscription API version of existing webhooks; whether product webhooks carry `tags` on the subscribed version.
