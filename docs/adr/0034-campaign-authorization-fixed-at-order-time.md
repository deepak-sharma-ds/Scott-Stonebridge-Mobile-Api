# Campaign authorization is fixed at order time; open deliveries block unlink and delete

**Context**: Whether a campaign was active could be judged when the order arrives or again when the email sends. Admins can also unlink a product or delete a campaign while deliveries are still waiting, which today leaves a null pairing that the dispatcher silently skips.

**Decision**: Authorization is judged once, at order time. A purchase made while the campaign was active still delivers if the campaign is paused or ended later; an order placed while it is not active goes to Needs Review. A Campaign Product cannot be unlinked, and a campaign cannot be deleted, while it has open deliveries (pending, sending or Needs Review). Re-checking at send time was rejected because it would punish customers for an admin action after they paid.

**Consequence**: Pausing a campaign does not stop deliveries already earned. Admins must resolve or cancel open deliveries before unlinking or deleting. Order refund state is checked live at send time (the Live Order Check: a cancelled order or refunded unit is cancelled instead of emailed, and an unreachable Shopify retries rather than skips). A pending delivery whose pairing was lost anyway is moved to Needs Review by the dispatcher rather than skipped silently.
