# Multi-Topic Facet Completeness, Additive Boosting, and Relevance Gating in Catalog Search

## Context
Following the implementation of ADR 0012, testing revealed that single-topic searches (such as "love readings") still returned unrelated in-person readings (*1-2-1 Reading With Scott*, *Online Group Reading With Scott*) and non-matching email readings (*Messages From Heaven*, *Future Two Question Email Reading*).

Investigation identified two specific ranking bugs:
1. **Trailing Free-Text OR-Expansion**: `ToolExecutor::buildStorefrontSearchQuery` emitted `tag:"Love" OR title:"love" OR love`. The loose trailing word `love` triggered Shopify Storefront API's broad keyword search, matching general product descriptions and vendor pages across unrelated products.
2. **Ungated Positive Scoring for Readings**: `ToolExecutor::rankCatalogResults` awarded `+3.0` points unconditionally to any product categorized as a reading when the customer's query contained the word "reading". Because every reading received this base bonus, all returned candidate nodes had positive scores > 0, causing the AI to return 10 items (including unrelated readings) as "love readings".

## Decision
1. **Deterministic Storefront Query Construction**:
   - For queries matching recognized Topic Facets (`Love`, `Future`, `Heaven`, `Tarot Card`, `Crystal Ball`, `Astrology Outlook`, `Attraction Ritual`, `Energy`, `Ask A Question`), construct strict GraphQL queries containing only `tag:"<Tag>" OR title:"<Topic>"` without appending loose, unquoted trailing search words.
2. **Facet Completeness & Multi-Topic Additive Boost**:
   - Calculate candidate scores by evaluating each requested facet independently:
     - **Tier 1 (Exact Tag Match)**: `+5.0` points per requested facet.
     - **Tier 2 (Title/Handle Keyword Match)**: `+3.0` points per requested facet.
   - Products satisfying multiple requested facets (e.g., `Love` + `Future` for `"future love reading"`) accumulate additive boosts and strictly outrank single-facet matches.
3. **Relevance Gating & Hard Cutoff**:
   - When one or more specific topic facets are queried, candidate products must score $> 0$ on the requested topic facet evaluation.
   - Generic terms like "reading" or "email reading" do not satisfy a topic facet. Products lacking any match to the requested topic(s) receive a topic score of `0` and are completely disqualified (`array_filter`).
4. **Conflict Suppression**:
   - Non-requested topic signals do not contribute to candidate rank. Products carrying unrequested topics are only preserved if they have a valid match to the requested topic.
5. **Diverse Best-Seller Showcase for Broad/Emotional Queries**:
   - When no specific topic facet is detected in general inquiries (e.g. "what readings do you recommend?", "i feel lost"), bypass relevance gating and query the curated `email-readings` collection directly, returning top diverse readings across categories.

## Consequences
- Single-topic searches (e.g. "love readings") return only the dedicated love readings matching `/collections/email-readings/love`.
- Multi-topic queries (e.g. "future love reading") rank compound items (*Your Future Love Reading & Predictions*) above single-topic readings.
- In-person and cross-topic readings (*1-2-1 Reading*, *Online Group Reading*, *Messages From Heaven*) are 100% excluded from topic-specific carousels.
- Broad guidance queries continue to provide high-converting, diverse reading options.
