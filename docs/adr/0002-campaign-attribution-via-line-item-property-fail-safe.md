# Campaign attribution via hidden line-item property, fail-safe on resolution failure

**Context**: The same Shopify product can be promoted by multiple Klaviyo campaigns (Campaign A and Campaign B both link to Product X). A purchase of Product X must resolve to exactly one (campaign, product) pairing so the correct pre-generated response is sent. This was the primary open blocker in the design.

**Decision**: Campaign links use a Shopify cart permalink carrying a hidden (underscore-prefixed) line-item property, `_campaign_key`. This flows through cart → checkout → the `orders/paid` webhook payload's `line_items[].properties[]`, read exactly the way Email Reading Automation already reads customer question-answers off the same payload shape today. If `_campaign_key` is missing, refers to an unknown Marketing Campaign, or resolves to a campaign whose `status` isn't `active`, the delivery is marked `failed`, an admin is notified, the Shopify order is never auto-fulfilled, and the delivery is never retried (this is a data/config problem, not a transient one) and never falls back to a guessed campaign.

**Considered and rejected**:
- **Cart-level attributes** (`attributes[key]=value`) — these are order-wide, not per line item. Can't distinguish which of two different campaign products (from two different campaigns) in one cart belongs to which campaign.
- **Shopify product tags** — already rejected precedent in this codebase (`docs/development plans/Email-Reading-Webhook-Automation.md`): tags are mutable from Shopify admin and not reliably present on webhook line items.
- **Duplicating the product per campaign** — would multiply the Shopify catalog for no functional benefit, and doesn't solve attribution, just moves the ambiguity to "which duplicate did they buy."

**Consequence**: Shopify cart permalinks only attach line-item properties to the *first* product when a permalink lists multiple variants (comma-separated). A campaign promoting more than one unlisted product must use one separate permalink/button per product in the email — never a combined multi-item link, or the second product loses attribution and hits the fail-safe path.
