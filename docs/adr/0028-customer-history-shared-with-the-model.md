# Customer History Shared With the Model

Status: accepted

Partly supersedes [0025](0025-compliance-gate-embeddings-freshness-and-epistolary-prompts.md) (the decisions to inject only a compact theme line and to reject sending past readings to the model).

## Context
ADR 0025 kept returning-customer prompts small: only a 15-word theme line of earlier cards and headings, plus an embedding similarity check to avoid repeated phrasing. That prevents recycled readings, but the model cannot continue a conversation it knows nothing about. Customers who order again and refer to what they asked or were told before get a reading that ignores it, which is a strong "AI-generated" signal.

The business wants every reading for a returning customer to build on what that customer previously asked and what Scott told them, across every Reading Product. Passing history is context for one request, not training: the model does not learn from it.

## Decision
1. **Customer History** (see the glossary) is given to the model on every reading for a returning customer. The customer is matched by email (case-insensitive comparison, stored as received) or Shopify customer ID. Only Reading Product deliveries created before the current one count.
2. **Two tiers.** Sent deliveries contribute the customer's answers plus a **History Digest**. In-flight deliveries (pending, generated, sending) contribute answers only and the reading must not claim to have said anything about them. Failed, cancelled and Compliance Hold deliveries are never included.
3. **The digest is written once, in the background, after the email is accepted**, from the response as sent, and stored on the delivery. Failure never blocks delivery; the delivery then contributes answers only.
4. **Volume is bounded by optional settings** (token budget, max entries, max age); empty means unlimited. Newest entries are kept first.
5. **Rules and data are separated.** Rules sit in a new global system-prompt section so a per-product Formatting Contract override cannot drop them. The data is a delimited block in the user message, built in code and never rendered through Blade, and the model is told to treat it as data.
6. **Every reading for a returning customer must refer back to the history at least once**, enforced by prompt only in this release.
7. **The Freshness Protocol is unchanged** and keeps its separate job of preventing repeated phrasing and cards.
8. **Audit, not snapshot.** Each delivery records which deliveries were in its history, how many were dropped and an approximate token count, not a copy of the text.
9. **Image answers are shown only as "photo supplied"**; past images are never re-sent.

## Considered Options
- **Themes only (status quo, ADR 0025):** rejected — cannot produce continuity.
- **Full past reading text:** rejected — roughly 1,500+ tokens per past order and noisy; the digest keeps the continuity at a fraction of the cost.
- **Digest written in the same call as the reading:** rejected — adds output to every reading, complicates validation, goes stale when an admin edits before sending, and records readings that never get sent.
- **Digest written at the next order:** rejected — puts a model call and its failure risk on the critical path of the order that needs it.
- **Embedding-based retrieval of relevant entries now:** deferred — only worth adding when real customers reach the budget; the stored embeddings and similarity code keep it cheap to add later.
- **OpenAI Responses/Conversations API or File Search:** rejected — customer data held at a third party, 30-day default retention for stored responses, chain input still billed in full, our retry and validation flow would fork the chain, and per-product system prompts do not carry over.
- **Fuzzy customer matching:** rejected — a wrong merge would show one person's private questions to another.
- **Re-sending past images or describing them once:** rejected — cost, retention and extra personal data.
- **Post-generation check that the reading actually refers to history:** deferred — start with the prompt rule and measure.

## Consequences
- Repeat customers get continuity at a roughly constant, bounded extra token cost per order.
- More personal data is sent to OpenAI on every returning order; the privacy policy and deployment checklist must say so. Deleting a delivery removes its contribution; there is no per-customer opt-out yet.
- A digest is model-written and persists into later readings, so admins can view, edit and regenerate it.
- Known gaps: a customer using two emails with no customer ID is treated as two customers; gift orders put the recipient's questions under the buyer's history.
- Learning from the data (for example fine-tuning on approved readings) remains a separate future effort.
