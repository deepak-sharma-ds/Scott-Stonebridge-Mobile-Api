# Deterministic Catalog Search, Tag-Aware Ranking, and Full Order Line Item Visibility

## Context
When customers asked the AI chatbot about readings on specific topics (e.g. "Love", "Future", "Heaven"), the chatbot previously returned only in-person readings (*1-2-1 Reading With Scott* and *Group Reading With Scott*) or stated that no products were available.

Investigation revealed three root causes:
1. **Greedy Collection Mapping in Catalog Search**: `ToolExecutor::mapQueryToCollection` intercepted any query matching `\breadings?\b` and forced Shopify collection `readings`. In Shopify, the `readings` collection contains only the two in-person readings, while the store's 29 email reading products live in `email-readings` and are indexed by specific tags (`Love`, `Future`, `Heaven`, `Tarot Card`, `Crystal Ball`, `Astrology Outlook`, `Attraction Ritual`, `Energy`, `Ask A Question`).
2. **Aggressive Prompt Token Truncation for RAG**: The system prompt token budget was constrained to 800 tokens in `config/sales.php`, causing `PromptBuilderService` to truncate 100% of injected store knowledge before reaching the LLM.
3. **Missing Line Items and Delivery Details in Order Queries**: Admin GraphQL queries (`adminOrdersSearchQuery` and `adminCustomerOrdersQuery`) omitted `lineItems` and `shippingLine`, leaving the AI unable to answer customers asking what they purchased or what delivery option was chosen (*SAME DAY Guarantee* vs *Standard Delivery*).

## Decision
1. **Deterministic Tag-and-Title Catalog Search**:
   - `ToolExecutor` and `ProductRecommendationService` now preserve topic terms.
   - Specific topics (`love`, `future`, `heaven`, `tarot`, `crystal ball`, `astrology`, `energy`, `ask a question`) build Storefront queries utilizing tags and titles (`tag:"<Tag>" OR title:"<Topic>" OR <Topic>`).
   - Broad collection handles (`email-readings`, `meditations`, `crystals`, `readings` [in-person only], `bracelets`, `necklaces`, `gift-cards`) are mapped only when the customer makes a broad category request without specific topic modifiers.
2. **Intent-Aware Product Ranking**:
   - Products returned from Storefront queries are ranked dynamically: reading queries prioritize reading types and tags; physical goods queries prioritize physical items; noise items like Gift Cards are penalized unless explicitly requested.
3. **Dual-Tier RAG and Prompt Token Budget**:
   - Expanded `system_prompt_max_tokens` from 800 to 3,000 in `config/sales.php`.
   - Enhanced `StoreKnowledgeService::rankedRows` with targeted topic and policy boosting (`SHIPPING_POLICY`, `REFUND_POLICY`, `TERMS_OF_SERVICE`, `PRIVACY_POLICY`, founder biography).
4. **Comprehensive Order Line Items and Delivery Option Extraction**:
   - Extended `OrderTrackingDTO` and `CustomerGraphOrderMapper` with `lineItems` (including title, variant title, quantity, price, custom attributes) and `shippingTitle`.
   - GraphQL queries now request `lineItems(first: 20)` and `shippingLine { title }`, enabling the AI to answer "when will I get my delivery?" and "what did I order?" with exact purchased options.

## Consequences
- Queries for "Love", "Future", and "Heaven" reliably surface the corresponding email readings.
- Customers inquiring about order details and delivery turnaround receive exact line items, selected custom attributes, and delivery guarantees.
- Knowledge base retrieval for store policies and Scott's biography operates deterministically without being cut off by prompt token limits.
