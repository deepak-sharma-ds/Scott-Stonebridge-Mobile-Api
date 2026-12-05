# The Delivery Row Is the Single Source of Truth for When an Email Sends

Status: accepted

## Context
Both email pipelines queued a long-delayed send job (3-7 days) at order time and treated the delivery row and that job as two independent records. Admin features (reschedule, Send now, cancel, resend, edit) changed the row but not the queued job, so they drifted apart: a rescheduled delivery still sent at its old time, a cancelled-then-restored delivery had no job left, and Send now / resend left a stale job that could race a second email. The webhook side had a matching flaw: events were stored and then processed inline, so a failure after the store made Shopify's retry look like a duplicate and the order was lost.

## Decision
1. **The row decides, not a job.** A scheduler runs every minute (`readings:dispatch-due`, `campaign-emails:dispatch-due`), atomically claims deliveries that are due (`generated`/`pending` -> `sending`, writing a claim token) and queues an *immediate* send job bound to that token. No delayed jobs are queued.
2. **Every state change is one status-guarded UPDATE** inside a per-context lifecycle service (`EmailReadingDeliveryLifecycle`, `CampaignDeliveryLifecycle`): reschedule, send now, cancel, reactivate, resend, mark sent manually, expedite, webhook cancel. Admin edits no longer touch status; the free-form Status dropdown is gone.
3. **Claim token + `sent_at` give idempotency.** The job re-validates its token every run; `sent_at` is stamped right after the mail leaves so a retry finalizes instead of re-sending. Jobs from before this change carry no token and are inert.
4. **A `sending` delivery is frozen** to admin actions. A claim stuck past `stuck_after_minutes` is finalized (mail already sent), released once, then marked failed with an admin alert.
5. **Webhooks are store-first.** The HTTP request stores the event (deduplicated per endpoint + webhook id) and queues `ProcessShopifyWebhookEventJob`; a failed store answers 5xx. Handlers per context record an outcome (`processed`/`ignored` with a reason/`failed`); failures retry with backoff and are replayable (`webhooks:retry`, admin page).
6. **Flows are separated by registry plus the `vip` tag**, snapshotted locally at sync time because webhook payloads carry no tags.

## Considered Options
- **Keep delayed jobs and make them self-validating (per-delivery dispatch token rotated on every edit):** rejected - stale jobs would sit in the queue for up to 7 days, delay semantics differ across queue drivers (e.g. SQS caps delay at 15 minutes), and every new admin action would have to remember to re-queue.
- **Delete the stale job row on every edit:** rejected - requires matching serialized payloads, cannot remove a reserved job, and ties the design to the database queue driver.
- **Share one lifecycle between the two flows:** rejected to honour ADR 0001 (flows stay isolated); the cost is deliberate mirrored code.

## Consequences
- **The scheduler is now critical infrastructure.** If `schedule:run` is not in cron, nothing sends. `email-automation:health` alerts when due deliveries are not being claimed. Workers must also consume the mail, webhook-inbox and reading queues.
- Sends can be up to a minute later than their Due Date.
- A tiny duplicate window remains: the process dying after `Mail::send` but before `sent_at` is stamped. Accepted - a lost paid-for email was judged worse than a rare duplicate.
- Admin-edited content is always what is sent (the job reads the row at send time); a send claimed seconds earlier cannot be edited, by design.
