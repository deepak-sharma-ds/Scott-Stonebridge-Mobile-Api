# Unresolvable Vip lines always go to Needs Review; no default response body

**Context**: With PDP links, a bundle can contain a Vip Product linked to the customer's campaign next to one that is not. The research proposed a product-default response body, and automatic attribution from weaker evidence (such as a recent Klaviyo click by the same email), so the unlinked product still got an email.

**Decision**: Every Vip line that cannot resolve to exactly one active Campaign Response is held in Needs Review from the start, with a specific reason. There is no default body and no automatic use of weaker evidence, which may only be shown to the admin as suggestions. This extends [ADR 0002](0002-campaign-attribution-via-line-item-property-fail-safe.md) (never guess) and [ADR 0005](0005-manual-admin-repair-of-attribution-failures.md) (admin repair). Non-Vip lines are out of scope here.

**Consequence**: A customer may wait for an email until an admin acts, so alerts and reminders are required and Coverage Gap warnings try to prevent the situation. No wrong email is ever sent. Supersedes the default-body and evidence-tier recommendations in the research report.
