# Campaign Email Automation is fully isolated from Email Reading Automation

**Context**: We need a new Klaviyo-campaign-driven email flow (Campaign Email Automation) that must not risk regressing the existing, production Email Reading Automation flow under any circumstance.

**Decision**: Mirror the reading flow's pattern exactly rather than extending it — separate webhook routes (`order-paid-campaign`, `order-updated-campaign`, `order-cancelled-campaign`), separate controllers, separate delivery table (`campaign_deliveries`), separate queues (`campaign-emails`, `campaign-emails-mail`). Zero shared code path with the reading flow's controllers/jobs/tables. The only shared infrastructure is genuinely generic: the `shopify_webhook_events` audit/dedup log (insert-only, no domain state) and the extracted `ShippingScheduleResolver` service (same scheduling algorithm, separate config namespace per feature).

**Why**: Shopify already supports multiple webhook subscriptions on the same topic pointing to different URLs — proven in this repo today (`orders/paid` already has 3 separate subscriptions: legacy, meditation-audio, reading). Isolation costs nothing operationally and guarantees the existing flow's code paths are never touched by this build.

**Considered and rejected**: branching inside the existing reading controllers by widening their product-matching logic. Rejected because it would require editing production code that's explicitly rule-locked ("existing flows must stay untouched"), for no benefit — the two flows share no business logic worth the coupling risk.
