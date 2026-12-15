# AI Chatbot

A storefront chat widget that answers shopping/store questions and calls Shopify MCP tools (catalog, cart, policy, customer orders) on the customer's behalf, backed by a retrieval-augmented knowledge base of synced store content. Independent of the [Campaign Email Automation](../campaign-email-automation/CONTEXT.md) and [Email Reading Automation](../email-reading-automation/CONTEXT.md) contexts — no shared tables or code paths.

## Language

**Chatbot Config Row** (`configurations` table, `name` prefixed `Chatbot.`):
A tunable numeric/boolean/array chatbot setting (rate limits, MCP retry/backoff, cache TTLs, intent-confidence thresholds, truncation lengths) stored as a plain-string `Configuration` row, following the naming convention `Chatbot.<Group>.<key>` (e.g. `Chatbot.RateLimit.stream_per_minute`, `Chatbot.Mcp.retry_count`). `<Group>` mirrors the subsystem the value belongs to (RateLimit, Mcp, Intent, Knowledge, Personalization). Read exclusively through the Chatbot Config Repository — never via the raw `Configuration::getConfig()` call or the global `config()` helper.
_Avoid_: Chatbot Setting (used interchangeably but prefer this term for consistency), Config Value (too generic — could mean any `configurations` row, not specifically a chatbot one)

**Chatbot Config Repository**:
The single typed read path for Chatbot Config Rows (`app/Services/AI/ChatbotConfigRepository.php`). Casts each raw string value to its real type (float/int/bool/array) via a type map declared inside the class itself, and exposes named typed accessors (e.g. `generationTemperature(): float`). Does not modify `Configuration`, `AppServiceProvider::configHandler()`, or the admin CRUD — those stay exactly as they behave for every other feature's settings. See [ADR 0006](../../adr/0006-chatbot-config-via-typed-repository-not-model-changes.md).

**System Prompt**:
The chatbot's persona/brand-voice/HARD-RULES/tool-usage instruction text, rendered from `resources/views/ai/prompts/system.blade.php`. Deliberately git-tracked, not a Chatbot Config Row — distinguished from Chatbot Config Rows by controlling *behavior/policy* rather than a tunable number. See [ADR 0007](../../adr/0007-chatbot-system-prompt-stays-git-tracked.md).

**Customer Access Token Bridging**:
Seeding `ChatSessionContext.customerAccessToken` from a token supplied by the storefront theme at chat-start/message time, so an already-logged-in shopper skips the Customer MCP OAuth popup for that turn. As of this writing, only the API-side acceptance of such a token exists — the storefront theme does not yet source and send one, so the popup still appears in production. See [ADR 0008](../../adr/0008-double-login-fix-split-api-vs-theme.md).
_Avoid_: "the double-login fix" (implies the whole problem is resolved — it isn't, until the theme side is done too)

**Store Knowledge Row** (`store_knowledge` table):
A retrievable unit of AI-summarized store content — either an entire synced Shopify page/article/policy/product/URL (when short), or one Knowledge Chunk of one (when long). Retrieved via a hybrid keyword+semantic+recency ranking to build the prompt's STORE KNOWLEDGE block.
_Avoid_: "one row per document" (no longer always true — a long document is several rows, one per chunk)

**Knowledge Chunk**:
One section of a long document that crossed the Chunking Threshold, stored as its own Store Knowledge Row with its own AI summary and embedding — `handle` suffixed (`about-scott#0`, `about-scott#1`, …), `chunk_index` set to its 0-based position, `document_handle` set to the shared unsuffixed handle. A chunked document has no separate "whole-document" row — its chunks fully replace it; the ranking pipeline may surface one or several of a document's chunks together for one question. See [ADR 0009](../../adr/0009-knowledge-chunking-as-sibling-rows.md).
_Avoid_: "sub-document" (the chunk *is* a Store Knowledge Row, not a lesser child concept the retrieval pipeline treats specially)

**Chunking Threshold**:
The check (`config('sales.knowledge.chunking.*')`) deciding whether a document gets split into Knowledge Chunks: word count ≥400 **or** 2+ headings. Below both, the document stays a single unchunked Store Knowledge Row.

**Document Handle**:
The shared, unsuffixed handle every row belonging to one document has in common (`store_knowledge.document_handle`), set on every row synced since chunking shipped — including unchunked ones. Used to find and reconcile a document's full row set on each sync. Rows from before chunking existed have `document_handle = null`.

**Chunk Reconciliation**:
The per-sync step that deletes any Store Knowledge Rows for a document that no longer correspond to its current Knowledge Chunk set — e.g. a document that used to need 5 chunks now needs 2, or a document that was one row is now split into 3. Matches on Document Handle, plus a fallback match on the bare `handle` for legacy pre-chunking rows that never got one.

**Knowledge Retrieval Degradation**:
The state where semantic (embedding-based) search for a turn's Store Knowledge Rows failed and the system fell back to keyword-only matching after one retry. Distinct from "no knowledge exists" — the model is given a visible hedge note in this state so it doesn't assert false confidence that no information is available.

**Raw-Chunk Embedding**:
The embedding vector for a Store Knowledge Row is computed from `"{title}\n\n{raw_content}"` — the chunk's actual text — not from its AI summary. The summary is still generated and stored (it's what gets injected into the STORE KNOWLEDGE prompt block to save token budget), but it no longer feeds the vector. Before this, a paraphrased question could miss a row entirely if the detail it needed had been compressed out by the ≤300-token summarisation pass — the exact cause of the same underlying question ("who is Scott") answering inconsistently depending on phrasing. See [ADR 0011](../../adr/0011-embed-raw-chunk-and-rebalance-retrieval-weights.md).
_Avoid_: assuming the summary and the embedding are built from the same text — they diverged on purpose; the summary optimises for prompt token cost, the embedding for retrieval recall.

**Retrieval Weight Rebalance**:
The `sales.knowledge.retrieval.{fulltext_weight,semantic_weight,recency_weight,intent_boost}` config controlling how much each signal contributes to a candidate row's blended score in `rankedRows()`. Semantic (cosine) is intentionally weighted well above keyword (FULLTEXT/LIKE) — `0.75` vs `0.15` as of ADR 0011 — because keyword matching requires literal word overlap and swings hard across paraphrases of one question, while cosine similarity is the signal actually designed to survive rewording. Keyword score is kept as a secondary/tie-breaking contributor rather than removed outright — it still helps on short, literal queries (order numbers, exact product names) where semantic search adds little signal. See [ADR 0011](../../adr/0011-embed-raw-chunk-and-rebalance-retrieval-weights.md).

**Cart Snapshot** (`ChatSessionContext::$cartSnapshot`):
The live `/cart.js`-shaped cart the storefront sends as `context.cart` on every turn — the single source of truth for cart state. `get_cart` and `suggest_upsell` read it directly; nothing in this codebase creates or mutates a Shopify Cart object anymore. See [ADR 0010](../../adr/0010-storefront-cart-is-single-source-of-truth.md).
_Avoid_: "the cart" alone when a Storefront-API Cart object is meant — there isn't one; say Cart Snapshot for the storefront's cart or Cart Action Intent for a requested mutation.

**Cart Action Intent**:
The `cart_action` SSE chunk `update_cart` emits (`{action: 'add'|'update'|'remove', variant_id, quantity}`) — an instruction for the frontend to execute against the theme's own native Ajax Cart API, never an executed mutation. The model replies as if it already succeeded (optimistic confirmation); the frontend is the only thing that actually touches the cart.
_Avoid_: "cart_state" (the old chunk type from when the backend mutated a Storefront-API cart and echoed the result back — removed; nothing computes a cart_state anymore)

**Checkout Action Intent**:
The `checkout_action` SSE chunk `start_checkout` emits (`{path: '/checkout'}`) — tells the frontend to navigate to the theme's own checkout entry point for whatever cart currently exists. Replaces the old `checkout_link` chunk, which carried a Shopify-hosted checkout URL resolved from a Storefront-API cart id.

**Shown Variant Guard**:
The check in `update_cart` (`ChatSessionContext::$shownVariantIds`) rejecting any `variant_id` that wasn't actually surfaced to the customer this conversation (via `search_catalog`/`get_product_details`) or isn't already present in the Cart Snapshot. Seeded from the same persisted `shown_entities` window (bounded by `chatbot.tokens.history_tail`) already rendered into the model's own visible history for reference resolution — the guard never rejects something the model can legitimately "remember" seeing.

**Topic Facet**:
A canonical theme/topic classification recognized in customer queries that maps directly to Shopify product tags and titles on the Scott Stonebridge store (e.g., `Love`, `Future`, `Heaven`, `Tarot Card`, `Crystal Ball`, `Astrology Outlook`, `Attraction Ritual`, `Energy`, `Ask A Question`).

**Multi-Topic Additive Boost**:
The ranking mechanism where products matching multiple requested topic facets (e.g. `Love` + `Future`) receive cumulative Tier 1/Tier 2 boosts. Facet completeness dominates: dual-facet matches rank higher than single-facet matches, and single-facet matches rank higher than non-matches.

**Relevance Gating**:
The hard candidate qualification filter applied when a query contains one or more specific topic facets. Candidate products with zero topic or category relevance to the requested facets are completely dropped from the response (`score <= 0`), preventing unrelated items (such as in-person readings or heaven readings) from polluting topic-specific carousels.

**Conflict Suppression**:
The explicit disqualification of products tagged with unrequested, mutually exclusive topics when they lack any match to the customer's requested topic. If a product shares multiple tags (e.g. `Love` + `Future`), it remains eligible for both, but unrequested tags do not add boosting points.

**Diverse Best-Seller Showcase**:
The fallback catalog behavior activated when a customer asks broad, non-topical, or emotion-based questions (e.g. "what readings do you recommend?", "i feel lost"). Bypasses relevance gating and queries the curated `email-readings` collection to return top, versatile readings across categories without empty result states.

**Structured Visual Hierarchy**:
The standard markdown formatting blueprint for chatbot prose responses designed to eliminate monolithic text walls. Employs bold topic taglines, categorized bullet points with spiritual micro-accents (`✨`, `🕊️`, `🔮`, `💫`), double-spaced breathing room, and engaging call-to-action closing questions.

**Curated Category Highlights**:
The structured textual lead-in preceding product carousels during category discovery. Summarizes available reading/product formats (e.g. Quick Spreads vs Deep Timelines vs Targeted Questions) to guide customer decision-making before exploring individual product cards.

**Always-On Discovery Carousel**:
The rule requiring the AI sales agent to invoke `search_catalog` on all discovery, guidance, and recommendation inquiries (e.g., "what readings do you offer?", "which reading is right for me?"). Pairs structured text explanations directly with interactive, swipeable product cards so customers can immediately view details or add items to their cart.

**Inline Knowledge Ingestion**:
The on-demand knowledge sync pipeline executed via `php artisan knowledge:sync {shop} --now`. Connects to the primary application queue driver (`database` or `sync`), allowing operators to pull, summarize (gpt-4.1-mini), and embed (text-embedding-3-small) all Shopify Pages, Blog Articles, and Policies synchronously without requiring Redis.

**Relevance Gate Immunity**:
Any product returned by Shopify whose title or handle directly matches the customer's search tokens is granted Relevance Gate Immunity — it bypasses topic-facet relevance gating completely and is prioritized at the top of the returned product card set. Topic-facet relevance gating is reserved for broad thematic category inquiries (e.g. "love readings", "future predictions") and never suppresses direct product name queries (e.g. "Spirit Guide Meditation", "Protection Candle").

**Multi-Pass Search Fallback**:
The three-tiered catalog retrieval pipeline that guarantees high recall across exact titles, plural variations, and mobile typos:
- Pass 1 (Direct Query): Executes the query against Shopify Storefront API as-is.
- Pass 2 (Prefix Wildcards): If Pass 1 returns 0 items, appends trailing wildcards to non-noise terms (e.g. `spirit* meditation*`).
- Pass 3 (Fuzzy Normalization): If Pass 2 returns 0 items, corrects misspelled terms using Levenshtein distance against known store vocabulary (`spirite` -> `spirit`, `tarrot` -> `tarot`, `cristals` -> `crystals`, `medatition` -> `meditation`).

**Exact Title Dominance**:
The scoring rule that grants products an overwhelming score boost (+20.0) when their title or handle directly contains the customer's search terms. Ensures that exact and specific product searches (e.g. "Spirit Guide Meditation", "You & Me Love Reading") always appear at position #1 in the product carousel, while category exploration and broad recommendations remain ranked by multi-topic additive boosting.

**Discriminative Token Matching**:
The catalog matching discipline that identifies critical differentiating tokens (such as "guide" in "Spirit Guide Meditation", numbers like "3" in "3 Card Love Reading", or specific gemstones like "amethyst"). Distinguishes near-identical titles by penalizing or eliminating competitor products that share common category words ("Spirit", "Meditation", "Reading") but omit the discriminator.

**Exact Match Isolation**:
The precision mode activated when a customer queries a specific product title and a product in the catalog satisfies 100% of the distinctive search tokens. Automatically prunes inferior partial matches (such as "Communicate with Spirit Meditation" when searching "Spirit Guide Meditation") to present only the exact product card requested, eliminating customer confusion from overlapping catalog titles.

**Structured Tool Context**:
The detailed feedback format returned in `ToolResult::messageForAi` from catalog search. Replaces opaque count-only strings ("Found 3 products") with explicit titles, handles, and formatted prices (e.g. `Found 1 exact match: "Spirit Guide Meditation" (Handle: spirit-guide-meditation, £18.99)`). Informs the language model exactly what product was returned on screen, preventing title conflation, subtitle hallucinations, or hybrid header formatting.

**Featured Product Spotlight**:
The conversational response structure for single-item product inquiries. Opens with a clean headline containing the exact product name and an inline spiritual accent (e.g. `✨ **Spirit Guide Meditation**`), presents a focused 2-3 sentence overview of that specific item's purpose, and closes with an action prompt inviting the customer to view details or add the item to their cart without referencing competitor titles.

**Canonical Delivery Window**:
The store's standard expected delivery calculation rules:
- **Same Day Delivery**: Guaranteed within 24 hours of order purchase (`created_at` + 24 hours). Matches shipping line titles or codes containing "same day", "guarantee", "express", or "expedited".
- **Standard Delivery**: 3 to 7 calendar days from order purchase (`created_at` + 3 days to `created_at` + 7 days). Applied for standard shipping lines or default fallback when unspecified.

**Dual Delivery Disclosure**:
The delivery disclosure architecture for customer order lookups:
- **Structured Payload (`order_tracking` chunk)**: Supplies `created_at` and a human-readable `estimated_delivery` window (e.g. `"3 Oct – 7 Oct 2026"` or `"Within 24 hours (by 1 Oct 2026, 2:00 PM)"`) to render delivery badges in the UI widget.
- **Conversational Prose**: System prompt instructs the AI to format order updates with visual hierarchy: Order number & status, Order purchase date, Selected shipping method, Calculated delivery timeline, and Itemized product list.

**Dynamic Shipping Options Tool** (`get_shipping_options`):
A dedicated tool querying Shopify GraphQL Admin `deliveryProfiles` in real time (cached with TTL). Retrieves active shipping zones, method definitions, prices, and descriptions across profiles (e.g. Email Readings vs Physical Goods) without hardcoding rates. Displaces the old fallback that routed shipping questions to generic policy search.

**Adaptive Timeframe Extraction**:
The algorithm that computes dynamic delivery windows from an order's selected shipping title:
- Detects 24-hour / Same-Day keywords (`SAME DAY`, `24hr`, `within 24 hours`) $\to$ `created_at + 24 hours`.
- Dynamically parses explicit day ranges in the title (e.g. `7 - 10 days` $\to$ `created_at + 7d` to `created_at + 10d`; `3 - 7 days` $\to$ `created_at + 3d` to `created_at + 7d`).
- Graceful Fallback: Defaults to 3–7 calendar days when no timeframe digits are detected (e.g. `Free Shipping`).

**Policy Tool Disambiguation**:
The search constraint ensuring that shipping, delivery, and dispatch inquiries route directly to `get_shipping_options` or the dedicated `shippingPolicy` body, completely preventing irrelevant policies (such as `privacyPolicy`) from being cited or surfaced when customers ask about shipping options.

**Shipping Method**:
A Shopify checkout shipping rate the customer selects at checkout (e.g. "Standard 7 - 10 days - Via Email", "SAME DAY GUARANTEE - Via Email"). Recognised by the email-reading automation from the order's shipping lines, so choosing a same-day Shipping Method expedites the reading automatically. Distinct from a Delivery Upgrade Product — the two coexist and neither replaces the other.
_Avoid_: delivery option (ambiguous — could mean this or a Delivery Upgrade Product)

**Delivery Upgrade Product**:
A Shopify product the store sells purely to speed up a reading's delivery (e.g. "Add SAME DAY Guarantee", the 48-hour guarantee). Bought as a normal product, so it can be added to the cart from the chatbot or a product page, including after the reading itself was already ordered. Fulfilled manually by the store's team, who match it to the reading order by customer email (most recent reading order) or an order ID the customer shares — nothing in the system acts on it automatically. Marked in Shopify by the Delivery Upgrade Tag.
_Avoid_: delivery option (ambiguous), shipping upgrade (implies a Shipping Method), add-on (too generic)

**Delivery Upgrade Tag** (`delivery-upgrade`):
The Shopify product tag that marks a product as a Delivery Upgrade Product. Added in Shopify admin by the store owner or the developer; the chatbot discovers Delivery Upgrade Products by this tag, so no code change is needed when a new one is created. Removing the tag silently removes the product from chatbot recommendations.

**Upgrade-Eligible Collection**:
A Shopify collection whose products make a cart eligible for a Delivery Upgrade Product recommendation. Starts as `email-readings` and `readings`; the list is a Chatbot Config Row so collections can be added without a deploy. A product that itself carries the Delivery Upgrade Tag never counts as an eligible reading, even if it sits in an eligible collection.





