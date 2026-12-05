# Draft Funnels Persist Per Step, for Never-Published Funnels Only

Status: accepted

## Context
A funnel could only be stored when the whole payload passed validation (at least one offer product with two items in total, a trigger, a placement, MAP and channel checks). An unfinished funnel in the three-step wizard (Trigger, Offer, Summary) therefore existed only in the browser. The client wants the configuration saved whenever the user clicks Next, so incomplete funnels can be continued later. The app already labels an inactive, never-published funnel as Draft (`published_at` is null).

## Decision
1. **Drafts are ordinary rows in `funnels` and `funnel_items`.** A draft is `inactive` with `published_at` null, shown by the existing Draft state in the list. There is no second table and no copy step.
2. **Two partial endpoints:** `POST /funnels/draft` creates the draft on the first Next and `PUT /funnels/{funnel}/draft` updates it. A section present in the request replaces the stored one; an absent section is untouched. `draft_step` (1 to 3, furthest step reached) is stored so the draft reopens on the right step.
3. **Validation on Next is shape-only** (types, `gid://` prefixes, lengths, colours, dates, existing limits). The full business rules still run at Save and at Activate or Resume. An empty name is stored as "Untitled funnel".
4. **Offer items are resolved through Shopify when saved**, so snapshots are always complete. If Shopify can't be reached (502) or a variant is gone (422) the Next click fails and nothing is stored for that request; the browser still holds the form.
5. **Only never-published funnels persist per step.** The draft endpoints refuse a funnel with `published_at` set. Active and paused funnels keep today's behaviour: edits are stored only on Save.
6. **Drafts never sync to Shopify**: no discount and no storefront-config publish.
7. **No automatic deletion** of abandoned drafts. Deleting a draft is local only and does not call Shopify.
8. **Implementation notes.** `draft_step` never goes down (the furthest step reached is kept) and is cleared when the funnel is first published. An empty name on a later Next keeps the stored name; "Untitled funnel" is only used on create.

## Considered Options
- **A separate `funnel_drafts` JSON table:** rejected, because it needs a copy step on Save and duplicates list, rename, duplicate and delete behaviour.
- **Browser storage only:** rejected, because the client explicitly wants it in the database.
- **Persisting Next on live funnels too:** rejected, because a half-edited live funnel would be stored and the next unrelated sync would publish it.
- **A stored working copy of a live funnel:** rejected as a much larger change than the request implies.
- **Tolerating unresolved items in drafts (IDs only):** rejected, because every consumer of `funnel_items` assumes complete snapshots.
- **Auto-deleting stale drafts:** rejected, because the point is retaining unfinished work.

## Consequences
- Users can leave and resume the wizard on a new funnel at any step.
- Abandoned drafts accumulate until deleted by hand (an empty-draft cleanup command remains a possible follow-up).
- Editing a published funnel is still all-or-nothing.
- A draft can hold items that later fail full validation; this is only surfaced at Save or Activate.
- The wizard changes in the frontend repo (create on first Next, resume from `draft_step`).
