# Discriminative Token Matching and Exact Match Isolation for Overlapping Catalog Titles

## Context
1. **Catalog Title Overlap**: Several products in the Scott Stonebridge store share common spiritual keywords (e.g. *"Spirit Guide Meditation"* vs *"Communicate with Spirit Meditation"*, *"3 Card Love Reading"* vs *"6 Card Love Reading"*, *"1 Question Email Reading"* vs *"2 Question Email Reading"*).
2. **Title Conflation in AI Prose**: When `search_catalog` returned multiple partially-matching products for a specific single-product search, the tool's result string `messageForAi` only stated `"Found 3 products for '...'"` without informing the model which products were actually returned. Lacking visibility into the emitted products, the model conflated distinct titles into hybrid headers (e.g. `✨ Spirit Guide Meditation — Communicate with Spirit Meditation`).
3. **Carousel Ambiguity**: When a customer asked for a specific product by title, returning a carousel of multiple near-duplicate items diluted focus and caused the wrong card (e.g. `Communicate with Spirit Meditation`) to compete with or overshadow the customer's intended item.

## Decision
1. **Discriminative Token Matching**:
   - In specific product queries, distinguish key discriminator tokens (e.g., `"guide"`, numbers like `"3"` or `"6"`, specific mineral/gemstone qualifiers).
   - When an exact 100% token or phrase match exists in the candidate set, competitor products lacking the key discriminator are marked as inferior.
2. **Exact Match Isolation (Single Card Focus)**:
   - When a query represents a specific product search and an exact 100% match exists, `rankCatalogResults` isolates that product and prunes non-matching competitor candidates. The customer receives only the exact product card requested.
   - For broad category or exploration queries (*"love readings"*, *"all meditations"*, *"what readings do you have?"*), multi-card carousel behavior is preserved.
3. **Structured Tool Context in `messageForAi`**:
   - `search_catalog` returns structured product summaries directly in `messageForAi`:
     `Found 1 exact product match: "Spirit Guide Meditation" (Handle: spirit-guide-meditation, £18.99). Emitted to customer carousel.`
   - In multi-item discovery, it enumerates the top product titles and handles so the model knows the exact order and content of the carousel.
4. **Featured Product Spotlight Prompt Guidance**:
   - The system prompt instructs the model to spotlight the exact product returned by `search_catalog` using a clean headline (e.g. `✨ **Spirit Guide Meditation**`), provide a tailored 2-3 sentence overview, and invite the customer to add it to their cart, without mentioning competing catalog titles.

## Consequences
- Single-product searches guarantee 100% precision: searching *"Spirit Guide Meditation"* returns only *"Spirit Guide Meditation"*.
- The AI model receives full visibility into emitted cards and never conflates overlapping product titles in prose.
- Broad category queries (*"love readings"*, *"future predictions"*) remain 100% backwards compatible with multi-topic boosting and diverse carousels.
