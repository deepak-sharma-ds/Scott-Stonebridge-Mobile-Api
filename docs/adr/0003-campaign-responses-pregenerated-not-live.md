# Campaign responses are generated once per (campaign, product), ahead of send time

**Context**: Email Reading Automation generates a unique OpenAI response live, per order, because it's personalized to that customer's submitted question answers. Campaign Email Automation has no per-customer personalization input — every buyer of a given Campaign Product should receive the same campaign messaging, but each campaign must still have its own unique response even when the underlying product is identical across campaigns.

**Decision**: An admin action in Laravel (reusing the existing OpenAI-call pattern from `EmailReadingGenerationService`) generates and stores exactly one `campaign_product_responses` row per `campaign_products` pairing, before the campaign ever sends. This is enforced by a unique constraint on the pairing, not by application logic alone. Order processing only looks up the pre-generated response by resolved (campaign, product) pairing — it never calls OpenAI at purchase time.

**Why**: Removes OpenAI latency and failure surface from the order-webhook critical path entirely. It also matches the actual data available — there's no per-customer question data to personalize with in this flow, so generating "live" would only add risk without adding value.

**Consequence**: If an admin registers a Marketing Campaign and links a product but forgets to trigger response generation before the campaign sends, purchases against that pairing hit the same fail-safe contract as [ADR 0002](0002-campaign-attribution-via-line-item-property-fail-safe.md) ("no response generated for pairing") — delivery marked `failed`, admin notified, no auto-fulfillment, no retry.
