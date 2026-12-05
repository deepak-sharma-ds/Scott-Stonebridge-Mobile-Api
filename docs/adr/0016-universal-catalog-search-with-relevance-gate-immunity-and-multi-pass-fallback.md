# Universal Catalog Search with Relevance Gate Immunity and Multi-Pass Fallback

## Context
1. **Accidental Facet Hijacking on Exact Product Searches**: When customers searched for specific products by title (e.g. *"Spirit Guide Meditation"*, *"Protection Candle"*), the presence of generic spiritual words (such as `"spirit"` or `"candle"`) triggered reading topic facets (`Heaven`), rewriting the search query to `tag:"Heaven" OR title:"spirits"` and throwing away the rest of the customer's query.
2. **Relevance Gating Suppressed Non-Reading Products**: `rankCatalogResults` dropped any product with `topicScore <= 0`. Products lacking email-reading tags (like audio meditations, physical items, crystals) were discarded even when their title was an exact match.
3. **Strict Typo Failure on Mobile**: Shopify Storefront search requires exact string matching for non-wildcard queries; minor mobile typos (e.g. `"spirite meditation"`) returned zero results.
4. **Collection Routing Conflict**: Specific product queries containing category words (e.g. `"Spirit Guide Meditation"`) were misclassified as broad collection browsing and mapped to the generic collection `meditations`, which was subsequently filtered out by topic gating.

## Decision
1. **Relevance Gate Immunity**:
   - Any product whose title or handle directly contains the customer's search tokens is granted Relevance Gate Immunity — it completely bypasses topic-facet relevance gating and cannot be dropped by `topicScore <= 0`.
   - Topic-facet relevance gating remains active for broad thematic reading searches (e.g. *"love readings"*, *"future predictions"*) to prevent unrelated reading pollution.
2. **Exact Title Dominance**:
   - Products whose title or handle directly matches the customer's query receive an overwhelming `+20.0` score boost, guaranteeing exact matches appear at position #1 in the carousel.
3. **Multi-Pass Search Fallback**:
   - **Pass 1 (Direct Query)**: Query Shopify with customer query terms.
   - **Pass 2 (Prefix Wildcards)**: If Pass 1 returns 0 items, append trailing wildcards (`spirit* meditation*`).
   - **Pass 3 (Fuzzy Normalization)**: If Pass 2 returns 0 items, correct common spiritual typos via Levenshtein distance (`spirite` -> `spirit`, `tarrot` -> `tarot`, `cristal` -> `crystal`, `medatition` -> `meditation`).
4. **Intelligent Routing (Category Browsing vs Specific Search)**:
   - Queries with multi-word specific titles or qualifiers bypass broad collection mapping and execute directly against the catalog search API. Broad category queries (*"show me meditations"*, *"all crystals"*) continue to map to their curated collection handles.

## Consequences
- Customers can search for any product in the store by name (readings, audio meditations, physical items, jewelry, crystals) and receive the exact matching product front-and-center.
- The system remains 100% backwards-compatible with existing topic facet isolation (ADR 0013) and always-on carousels (ADR 0015).
- Mobile typing errors and plurals are automatically tolerated via multi-pass fallback.
