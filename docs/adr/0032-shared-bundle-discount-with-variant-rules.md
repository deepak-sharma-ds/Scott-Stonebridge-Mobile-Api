# 0032 — Shared Bundle Discount with Variant Rules

**Status:** accepted (pending the spike in `.scratch/shared-bundle-discount/issues/01`)

## Context
Each active funnel created its own automatic app discount. Shopify allows 25 active automatic discounts per store, shared with the merchant's own and other apps. The merchant needs 100+ funnels active at once, so activation failed with "Limit of 25 automatic discounts reached".

## Decision
Replace the per-funnel discount with at most four shared automatic discounts (one per Combine Class) that run one Function. Each funnel's rules are stored as Variant Rules in a metafield on every offer variant. The Function reads the rules of the cart's variants, picks the winning funnel (the funnel named by the `_zb_funnel` line property first, otherwise the highest saving for the shopper, lowest funnel id on ties) and emits a discount only if the winner is in its own class. Rules are rebuilt from the database by a queued job serialized per shop. Funnel and variant settings, dates and combine flags stay per funnel and per variant. A one-time cutover command moves every active funnel, then the old per-funnel path and native mode are removed.

## Alternatives rejected
- **Pool several funnels per discount:** about 4–10 funnels per 10,000 bytes, so 100+ funnels use most of the 25 slots and break again on growth; one bad config affects the whole pool.
- **Draft-order or discount-code discounts (the UFE app's method):** no multi-currency on the draft method, no discount in the cart, and a rewrite of the discount path.
- **Store-level combine settings:** would change existing per-funnel behaviour.
- **Gradual migration with both systems:** two systems to maintain and a risk of double discounts while both are live.

## Consequences
- Discount slots used no longer depend on the number of funnels (at most 4).
- A variant's rule list grows with the funnels that share it; activation is blocked when it exceeds the size budget.
- The Function in the other repo changes; deploy it before the cutover command.
- Depends on the Function being able to read variant metafields (spike).

## Revision
The Function discounts only tagged lines (as today); there is no inference. It cannot read UTC time, so the backend keeps a funnel's rules on its variants only while the funnel is live and re-syncs when a window opens or closes (ticket 08).
