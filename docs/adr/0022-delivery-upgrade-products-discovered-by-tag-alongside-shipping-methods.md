# Delivery Upgrade Products Are Discovered by Tag and Run Alongside Shipping Methods

Status: accepted

## Context
The store sells same-day / 48-hour delivery two ways: a **Shipping Method** chosen at checkout ("SAME DAY GUARANTEE - Via Email", automated — the email-reading webhooks detect it from `shipping_lines`), and **Delivery Upgrade Products** ("Add SAME DAY Guarantee", the 48-hour guarantee) that Scott created so a customer can upgrade a reading that was already ordered. The upgrade products are fulfilled **manually** by Scott's team, matched by customer email or a shared order ID; no webhook or job reacts to them. The chatbot only ever surfaced the Shipping Method (ADR 0021), so customers who asked about faster delivery never learned the product existed.

## Decision
1. **Both mechanisms stay, as separate concepts.** The chatbot does not replace, merge or hide the Shipping Method. Delivery questions answer with the unchanged `shipping_options` card, followed by a separate `products` card of Delivery Upgrade Products.
2. **Discovery is by Shopify tag `delivery-upgrade`** (the Delivery Upgrade Tag), via a cached Storefront query. No product IDs or handles are hardcoded or listed in config, so Scott (or the developer) adds a new upgrade product in Shopify with no deploy — consistent with ADR 0021's "no code deployments for admin changes".
3. **Cart-aware recommendation** reuses the existing upsell seam (`UpsellService::getUpsells`): when the Cart Snapshot holds a product from an Upgrade-Eligible Collection (starting `email-readings`, `readings`; a Chatbot Config Row per ADR 0006), the Delivery Upgrade Product is injected as the **first** item of the `upsells` array with an additive `type: "delivery_upgrade"`, counted within `sales.upsell.max_results`. One change covers `/api/v1/ai/upsell/suggestions`, the `suggest_upsell` tool and the prompt's UPSELL CONTEXT block.
4. **Nothing in the email-reading automation changes.** `ShippingScheduleResolver::hasSameDayUpgrade` still keys on shipping lines only.

## Considered Options
- **Config list of product IDs/handles (ADR 0006 style):** rejected — every new upgrade product would need an admin/dev edit; tags are self-service.
- **Title matching on "guarantee"/"same day":** rejected — breaks on rename, and would match unrelated products.
- **Embedding the products inside the `shipping_options` payload:** rejected — changes a frontend contract that works today; a separate `products` event reuses the existing product-card UI.
- **Teaching the automation to expedite on the upgrade product:** out of scope; would be the proper long-term fix but requires a link between the upgrade order and the reading order (none exists today).

## Consequences
- **Accepted risk — double payment.** A customer with an eligible reading in the cart is recommended the upgrade product with no warning that the checkout Shipping Method does the same thing, and can pay for both. The bot cannot see the Shopify checkout shipping selection. The team reconciles/refunds by hand. This was a deliberate product decision, not an oversight.
- **Silent loss on tag removal.** Removing `delivery-upgrade` from a product removes it from chatbot recommendations without any error.
- **The promise is human, not systemic.** The bot is recommending something whose fulfilment depends on Scott's team noticing the add-on order. If that process lapses, the "guarantee" lapses.
- **In-person readings are eligible.** The `readings` collection holds in-person sessions, for which an email-delivery guarantee is semantically odd; accepted by the business, adjustable via the Chatbot Config Row.
- Reversing this later (e.g. migrating upgrades to real Shipping Methods or automating them) means removing one service seam and one tool branch — the glossary terms (Shipping Method, Delivery Upgrade Product) stay valid.
