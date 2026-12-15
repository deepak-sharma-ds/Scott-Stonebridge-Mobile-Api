# Manual admin re-pairing of Attribution Failures, distinct from automatic retry

**Context**: [ADR 0002](0002-campaign-attribution-via-line-item-property-fail-safe.md) established that the system itself never retries or guesses its way out of an Attribution Failure (missing/unknown `_campaign_key`, inactive campaign, no response generated yet) — it fails safe and notifies an admin. The new Campaign Deliveries admin listing needs a real recovery path for those notified admins, or failed deliveries stay stuck forever.

**Decision**: The admin Edit screen for a Campaign Delivery allows manually reassigning `campaign_product_id` to the correct pairing, after which Send/Resend can be used to complete the delivery. This is a deliberate *human* action taken by an admin who has diagnosed the actual cause (e.g. fixed the Klaviyo link, activated the campaign, generated the missing response) — it does not change the automatic webhook path, which still fails safe and never guesses. ADR 0002's "never retried, never guessed" describes the *system's* behavior on first resolution, not a ban on admin-initiated recovery.

**Consequence**: A `failed` delivery is not necessarily unrecoverable — check whether an admin has since re-paired and resent it before assuming a stuck row reflects an unresolved production issue.
