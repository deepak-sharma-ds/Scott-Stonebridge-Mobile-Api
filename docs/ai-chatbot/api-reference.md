# API Reference — AI Chatbot & Sales Agent

**Base URL:** `https://{your-domain}/api/v1/ai`

---

## Common Headers

| Header | Required | Description |
|---|---|---|
| `Content-Type` | Yes | `application/json` |
| `Accept` | Yes | `application/json` |
| `X-Correlation-ID` | No | UUID for log tracing across services |
| `Authorization` | Conditional | `Bearer {token}` — required only for `/knowledge/faq` |

---

## Response Envelope

Every response wraps in a consistent envelope:

**Success:**
```json
{
  "success": true,
  "message": "Human-readable message",
  "data": { ... }
}
```

**Error:**
```json
{
  "success": false,
  "message": "Error message",
  "errors": {},
  "meta": { "error_code": "snake_case_code" }
}
```

---

## Endpoints

### 1. Start Chat Session

**`POST /api/v1/ai/chat/start`**

Creates a new chat session. Resolves locale using a 5-step priority chain (`shopify_locale` → `locale` field → `Accept-Language` header → shop default → `en`). Seeds a welcome message if configured. Queues a first-run knowledge sync if the shop has no cached knowledge.

**Throttle:** Inherited global (60/min per IP)

**Request Body:**
```json
{
  "shop_domain": "demo.myshopify.com",
  "page_type": "product",
  "locale": "en",
  "shopify_locale": "fr",
  "shopify_customer_id": "gid://shopify/Customer/123",
  "metadata": {}
}
```

| Field | Type | Required | Notes |
|---|---|---|---|
| `shop_domain` | string | Yes | Shopify shop domain |
| `page_type` | string | No | `home` \| `product` \| `collection` \| `cart` \| `search` \| `account` \| `blog` \| `page` \| `unknown` |
| `locale` | string | No | Legacy locale hint |
| `shopify_locale` | string | No | From `window.Shopify.locale` — wins over `locale` |
| `shopify_customer_id` | string | No | Shopify Customer GID |
| `metadata` | object | No | Arbitrary key-value pairs |

**Optional Header:** `Accept-Language: fr-CA,fr;q=0.8` — used when `shopify_locale` and `locale` are absent.

**Response 201:**
```json
{
  "success": true,
  "message": "Chat session started.",
  "data": {
    "session_id": "uuid-v4",
    "shop_domain": "demo.myshopify.com",
    "locale": "fr",
    "status": "active",
    "created_at": "2026-05-18T10:00:00Z",
    "widget": {
      "persona_name": "AI Assistant",
      "avatar_url": null,
      "brand_color": "#7C3AED",
      "position": "right"
    }
  }
}
```

**Widget block (start-only):**

The `widget` object is merged into the `/chat/start` response only — it is NOT returned by `/chat/end` or `/chat/escalate`. Values come from `shop_settings` (columns `persona_name`, `avatar_url`, `brand_color`, `widget_position`). When no row exists for the shop, the controller falls back to the defaults shown above.

| Field | Type | Notes |
|---|---|---|
| `persona_name` | string | Bot display name. Default `"AI Assistant"` |
| `avatar_url` | string\|null | Avatar image URL. Default `null` |
| `brand_color` | string | 7-char hex (`#RRGGBB`). Default `"#7C3AED"` |
| `position` | string | `"left"` \| `"right"`. Default `"right"` |

**Common Errors:**

| Status | Error Code | Description |
|---|---|---|
| 422 | — | Validation failure |
| 500 | `chat_start_failed` | Unexpected server error during session creation |

---

### 2. Send Message

**`POST /api/v1/ai/chat/message`**

Send a user message and receive the AI reply (non-streamed). Runs the full pipeline: safety check → intent detection → context enrichment → product recommendations → prompt build → OpenAI completion.

**Throttle:** `throttle:ai-chat` (20/min per session)

**Request Body:**
```json
{
  "session_id": "uuid-v4",
  "message": "What products do you recommend?",
  "context": {
    "product_id": "gid://shopify/Product/123",
    "collection_id": "gid://shopify/Collection/456",
    "cart_items": [{"product_id": "123", "quantity": 1}],
    "cart_total": 42.50,
    "currency": "GBP"
  }
}
```

| Field | Type | Required | Notes |
|---|---|---|---|
| `session_id` | string (UUID) | Yes | |
| `message` | string | Yes | Max 2000 characters |
| `context` | object | No | Current page/cart context |

**Response 200:**
```json
{
  "success": true,
  "message": "Message processed.",
  "data": {
    "reply": "I'd recommend our bestseller...",
    "intent": "recommendation",
    "products": [
      {
        "id": "gid://shopify/Product/789",
        "title": "Premium Widget",
        "handle": "premium-widget",
        "price": "29.99",
        "currency": "GBP",
        "image_url": "https://cdn.shopify.com/..."
      }
    ],
    "usage": { "prompt_tokens": 450, "completion_tokens": 120, "total_tokens": 570 },
    "latency_ms": 843,
    "model": "gpt-4.1-mini"
  }
}
```

**Common Errors:**

| Status | Error Code | Description |
|---|---|---|
| 404 | `conversation_not_found` | Session ID does not exist |
| 422 | `safety_rejected` | Message failed safety check |
| 429 | `rate_limited` | 20/min session limit exceeded |
| 500 | `ai_unexpected_error` | OpenAI or pipeline failure |

---

### 3. Stream Message (SSE, function-calling)

**`POST /api/v1/ai/chat/stream/{session}`**

Server-Sent Events streaming with OpenAI function-calling. The backend orchestrates an OpenAI chat that may invoke any of the 11 [Function Tools](#function-tools); tool results are pushed to the client as typed SSE chunks AND fed back to the model for follow-up generation (up to 4 tool-call loops per turn).

POST (not GET) because the request body carries the full storefront context envelope — consume via `fetch` + `ReadableStream`, not the legacy `EventSource` API which is GET-only.

**Throttle:** `throttle:ai-chat-stream` (30/min per session)

**Request Body:**
```json
{
  "message": "Where is my order #1234?",
  "context": {
    "page_type": "home",
    "shop_domain": "demo.myshopify.com",
    "currency": "GBP",
    "locale": "en",
    "cart": { "id": "gid://shopify/Cart/abc", "item_count": 2 }
  }
}
```

**Response:** `Content-Type: text/event-stream`, `Cache-Control: no-cache, no-store, must-revalidate`, `X-Accel-Buffering: no`.

Each `data:` line is a standalone JSON object with a `type` discriminator. See the [SSE Chunk Types](#sse-chunk-types) section for every variant. Example stream for a "search for tarot decks" turn:

```
data: {"type":"products","products":[{"id":"gid://shopify/Product/1","variant_id":"gid://shopify/Variant/11","title":"The Fool Tarot","handle":"the-fool-tarot","image":"https://cdn.shopify.com/p1.jpg","price_minor_units":2499,"currency":"GBP"}]}

data: {"type":"text","content":"Here are some decks I think you'll like."}

data: {"type":"done","done":true}

data: [DONE]
```

> **Note:** The streaming response does not use the standard JSON envelope. The terminal `data: [DONE]` sentinel is emitted after the final `type:done` chunk so clients implemented for the OpenAI streaming format work as-is.

**Tool-call loop (internal):**
1. OpenAI streams text deltas → emitted as `type:text` chunks.
2. When the model emits a `tool_calls` finish, the backend resolves each call (Storefront MCP, Customer Account MCP, or internal service), emits its typed SSE chunk, and feeds the result back into the next OpenAI call.
3. Loop repeats up to 4 times. Final assistant turn emits `type:done`.

**Errors before stream starts** surface as the standard JSON envelope (`conversation_not_found`, `ai_safety_violation`, rate limit, etc.). **Errors mid-stream** emit `type:error` and the stream ends.

---

### 4. Get Chat History

**`GET /api/v1/ai/chat/history/{session}`**

Returns paginated message history for a session in chronological order.

**Throttle:** Inherited global (60/min per IP)

**Query Parameters:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| `per_page` | integer | 50 | Range: 1–100 |

**Response 200:**
```json
{
  "success": true,
  "message": "History fetched.",
  "data": [
    {"role": "user", "message": "Hello", "created_at": "..."},
    {"role": "assistant", "message": "Hi there!", "metadata": {...}, "created_at": "..."}
  ],
  "pagination": {
    "current_page": 1,
    "per_page": 50,
    "last_page": 1,
    "total": 4,
    "has_more": false
  }
}
```

**Common Errors:**

| Status | Error Code | Description |
|---|---|---|
| 404 | `conversation_not_found` | Session ID does not exist |

---

### 5. End Chat Session

**`POST /api/v1/ai/chat/end`**

Ends a session and queues `GenerateConversationSummaryJob`. If a captured lead with cart items exists, also dispatches `SendAbandonRecoveryEmailJob` with a 30-minute delay.

**Throttle:** Inherited global (60/min per IP)

**Request Body:**
```json
{
  "session_id": "uuid-v4"
}
```

**Response 200:** `ConversationResource` with `"status": "ended"`

**Common Errors:**

| Status | Error Code | Description |
|---|---|---|
| 404 | `conversation_not_found` | Session ID does not exist |
| 500 | `chat_end_failed` | Unexpected error ending session |

---

### 6. Escalate to Human

**`POST /api/v1/ai/chat/escalate`**

Escalates the session to human support. Sets `status = escalated` and dispatches `NotifyEscalationJob`.

**Throttle:** Inherited global (60/min per IP)

**Request Body:**
```json
{
  "session_id": "uuid-v4",
  "reason": "Customer frustrated with AI response",
  "customer_email": "customer@example.com"
}
```

| Field | Type | Required | Notes |
|---|---|---|---|
| `session_id` | string (UUID) | Yes | |
| `reason` | string | Yes | Free-text reason for escalation |
| `customer_email` | string | No | Customer contact email |

**Response 200:** `ConversationResource` with `"status": "escalated"`

**Common Errors:**

| Status | Error Code | Description |
|---|---|---|
| 404 | `conversation_not_found` | Session ID does not exist |
| 500 | `chat_escalate_failed` | Unexpected error during escalation |

---

### 7. Get Trigger

**`GET /api/v1/ai/triggers/{shop_domain}`**

Returns the highest-priority unfired trigger for the given shop and page type.

**Throttle:** `throttle:ai-triggers` (30/min per IP)

**Query Parameters:**

| Parameter | Type | Required | Notes |
|---|---|---|---|
| `page_type` | string | No | `home` \| `product` \| `cart` \| `collection` \| `all` |
| `session_hash` | string | No | Unique session fingerprint for fired-flag deduplication |

**Response 200 (trigger found):**
```json
{
  "success": true,
  "message": "Trigger fetched.",
  "data": {
    "has_trigger": true,
    "trigger": {
      "id": 1,
      "trigger_type": "exit_intent",
      "message": "Wait! You have items in your cart. Get free shipping on orders over £50.",
      "page_type": "cart"
    }
  }
}
```

**Response 200 (no trigger):**
```json
{
  "success": true,
  "message": "Trigger fetched.",
  "data": {
    "has_trigger": false,
    "trigger": null
  }
}
```

---

### 8. Record Trigger Event

**`POST /api/v1/ai/triggers/event`**

Records a trigger interaction event. Always returns 200. Dispatches `StoreConversionEventJob`.

**Throttle:** `throttle:ai-triggers-event` (60/min per session)

**Request Body:**
```json
{
  "event_type": "trigger_opened",
  "trigger_rule_id": 1,
  "session_id": "uuid-v4"
}
```

| Field | Type | Required | Notes |
|---|---|---|---|
| `event_type` | string | Yes | `trigger_opened` \| `trigger_dismissed` |
| `trigger_rule_id` | integer | Yes | |
| `session_id` | string (UUID) | Yes | |

**Response 200:**
```json
{
  "success": true,
  "message": "Event recorded."
}
```

---

### 9. Capture Lead

**`POST /api/v1/ai/leads/capture`**

Captures a visitor lead with email and an optional cart snapshot. Deduplicates by `session_id + email`.

**Throttle:** `throttle:ai-lead-capture` (5/min per session)

**Request Body:**
```json
{
  "session_id": "uuid-v4",
  "email": "visitor@example.com",
  "name": "Jane Smith",
  "source": "proactive_trigger",
  "cart_snapshot": {
    "item_count": 2,
    "total": 65.00,
    "currency": "GBP",
    "items": [{"product_id": "123", "title": "Widget", "quantity": 1}]
  }
}
```

| Field | Type | Required | Notes |
|---|---|---|---|
| `session_id` | string (UUID) | Yes | |
| `email` | string | Yes | Valid email address |
| `name` | string | No | Visitor display name |
| `source` | string | Yes | `proactive_trigger` \| `manual_input` \| `escalation` |
| `cart_snapshot` | object | No | Cart state at time of capture |

**Response 201:**
```json
{
  "success": true,
  "message": "Lead captured.",
  "data": {
    "lead_id": 42,
    "session_id": "uuid-v4",
    "email": "visitor@example.com",
    "status": "new"
  }
}
```

**Common Errors:**

| Status | Error Code | Description |
|---|---|---|
| 404 | — | Session not found |
| 409 | — | Lead already captured for this session + email |
| 422 | — | Invalid email or validation failure |

---

### 10. Get Upsell Suggestions

**`POST /api/v1/ai/upsell/suggestions`**

Returns upsell/cross-sell product suggestions and free-shipping gap based on the current cart contents.

**Throttle:** `throttle:ai-upsell` (20/min per session)

**Request Body:**
```json
{
  "session_id": "uuid-v4",
  "shop_domain": "demo.myshopify.com",
  "cart_items": [
    {"product_id": "gid://shopify/Product/123", "quantity": 1}
  ],
  "cart_total": 32.50,
  "currency": "GBP"
}
```

**Response 200:**
```json
{
  "success": true,
  "message": "Suggestions fetched.",
  "data": {
    "upsells": [
      {
        "id": "gid://shopify/Product/456",
        "title": "Matching Accessory",
        "handle": "matching-accessory",
        "price": "12.99",
        "compare_at_price": "19.99",
        "image_url": "https://cdn.shopify.com/...",
        "available": true,
        "tags": ["accessory", "bundle"],
        "type": "recommendation"
      }
    ],
    "free_shipping_gap": 5.01,
    "free_shipping_threshold": 50.00,
    "currency": "GBP"
  }
}
```

> **Note:** `free_shipping_gap` is `null` when the cart already qualifies for free shipping, or when no threshold is configured for the shop.

> **`type` (additive, ADR 0022):** every upsell item carries `type`, either `"recommendation"` (an ordinary Shopify product recommendation) or `"delivery_upgrade"` (a Delivery Upgrade Product — a product tagged `delivery-upgrade` that speeds up an email reading). When the cart holds a product from an Upgrade-Eligible Collection (default `email-readings`, `readings`), delivery upgrades are returned **first** and count towards `sales.upsell.max_results`. Clients that ignore unknown fields need no change. The same field appears on the `upsells` of the `upsell_offer` chunk (as `type` on each `UpsellProduct`).

---

### 11. Upsert FAQ Knowledge

**`POST /api/v1/ai/knowledge/faq`**

Upserts a custom FAQ entry into `store_knowledge`. Triggers immediate re-summarisation of the shop's knowledge base.

**Throttle:** `throttle:ai-knowledge` (30/min per IP)

**Auth:** Requires `Authorization: Bearer {shopify-token}` (`shopify.auth` middleware)

**Request Body:**
```json
{
  "shop_domain": "demo.myshopify.com",
  "question": "Do you offer gift wrapping?",
  "answer": "Yes! Add a note at checkout and we'll include gift wrapping for free."
}
```

**Response 201:**
```json
{
  "success": true,
  "message": "FAQ upserted.",
  "data": {
    "id": 99,
    "shop_domain": "demo.myshopify.com",
    "content_type": "faq",
    "title": "Do you offer gift wrapping?",
    "summary": "Shop offers free gift wrapping when customer adds note at checkout."
  }
}
```

---

### 12. Record Analytics Event

**`POST /api/v1/ai/analytics/event`**

Records a conversion funnel event. Dispatches `StoreConversionEventJob`. When `event_type` is `order_placed`, attributes revenue to the originating conversation.

**Throttle:** `throttle:ai-analytics-event` (120/min per session)

**Request Body:**
```json
{
  "session_id": "uuid-v4",
  "shop_domain": "demo.myshopify.com",
  "event_type": "order_placed",
  "product_id": "gid://shopify/Product/123",
  "order_id": "gid://shopify/Order/789",
  "revenue": 65.00,
  "metadata": {}
}
```

| Field | Type | Required | Notes |
|---|---|---|---|
| `session_id` | string (UUID) | Yes | |
| `shop_domain` | string | Yes | |
| `event_type` | string | Yes | See allowed values below |
| `product_id` | string | No | Shopify Product GID |
| `order_id` | string | No | Shopify Order GID |
| `revenue` | float | No | Amount in major currency unit (e.g. pounds, dollars) |
| `metadata` | object | No | Arbitrary key-value pairs |

**Allowed `event_type` values:**

| Event Type | Description |
|---|---|
| `chat_opened` | User opened the chat widget |
| `message_sent` | User sent a message |
| `product_clicked` | User clicked a recommended product |
| `upsell_clicked` | User clicked an upsell suggestion |
| `upsell_added_to_cart` | User added an upsell to cart |
| `lead_captured` | Lead email was captured |
| `checkout_started` | User initiated checkout |
| `order_placed` | Order was placed (attributes revenue) |
| `abandon_recovery_sent` | Abandon recovery email was dispatched |
| `trigger_fired` | A trigger rule was evaluated and fired |
| `trigger_opened` | User opened a trigger message |
| `trigger_dismissed` | User dismissed a trigger message |
| `escalation_triggered` | Session was escalated to human support |
| `chat_closed` | User closed the chat widget |

**Response 200:**
```json
{
  "success": true,
  "message": "Event recorded."
}
```

---

### 13. Customer Account OAuth — Start (PKCE redirect)

**`GET /api/v1/ai/oauth/customer/start`**

Kicks off the Shopify Customer Account API PKCE login flow. The chat widget opens this URL in a popup; the response is a `302` redirect to Shopify's hosted authorization page. State + PKCE verifier are stashed in cache keyed by a random `state` value with a 600-second TTL.

**Throttle:** `throttle:ai-oauth-start` (10/min per IP)

**Query Parameters:**

| Field | Type | Required | Notes |
|---|---|---|---|
| `session_id` | string (UUID) | Yes | Must reference an existing `ai_conversations.session_id` |
| `shop_domain` | string | Yes | Shop domain — letters/digits/dots/hyphens only |

**Behaviour:**
1. Fetches `https://{shop_domain}/.well-known/openid-configuration` (cached 1 h).
2. Generates a 64-char random `code_verifier` + `S256` `code_challenge` + 16-byte random `state`.
3. Stores `{verifier, session_id, shop_domain}` in cache under `ai:oauth:state:{state}`.
4. Redirects to Shopify's `authorization_endpoint` with `client_id`, `redirect_uri`, `code_challenge`, `code_challenge_method=S256`, `state`, `scope=customer-account-api:full`.

**Common Errors:** `422` `VALIDATION_ERROR` (invalid session/shop), `502` `OIDC discovery failed.` (Shopify well-known unreachable).

---

### 14. Customer Account OAuth — Callback

**`GET /api/v1/ai/oauth/customer/callback`**

Shopify redirects the user back here after they sign in. The endpoint verifies `state`, exchanges `code` + `code_verifier` at Shopify's `token_endpoint`, then persists the access token (encrypted-at-rest via the Laravel `encrypted` cast) bound to the chat session in `ai_customer_sessions`.

**Query Parameters:** `code` (string), `state` (string) — both supplied by Shopify.

**Response:** `200 text/html` — a tiny page that `postMessage`s `{type:'scs_oauth_done', session_id}` to `window.opener`, then closes the popup. On failure (`400`) the same template renders an error message and closes after 1.5 s.

```js
window.addEventListener('message', (evt) => {
  if (evt.data?.type === 'scs_oauth_done') {
    refreshAuthStatus(evt.data.session_id);
  }
});
```

---

### 15. Customer Account OAuth — Status

**`GET /api/v1/ai/oauth/customer/status`**

Cheap polling endpoint the widget can hit to discover whether the chat session is authenticated. Returns `{authenticated:false}` when no row exists or the persisted token has expired.

**Query Parameters:** `session_id` (UUID, required).

**Response 200:**
```json
{ "authenticated": true, "expires_at": "2026-05-25T18:30:00+00:00" }
```
or
```json
{ "authenticated": false }
```

---

## Function Tools

The streaming endpoint advertises the following OpenAI function tools to the model. Names match `App\Services\AI\Tools\ToolDefinitions`. The model chooses which to invoke per turn; each invocation results in one typed SSE chunk pushed to the client (see [SSE Chunk Types](#sse-chunk-types)).

### Tool dispatch matrix

| Tool | Source | Cache TTL | SSE chunk emitted |
|---|---|---:|---|
| `search_catalog` | Storefront MCP | 120 s | `products` |
| `get_product_details` | Storefront MCP | 300 s | `product_detail` |
| `get_cart` | Internal — reads `context.cart` directly (ADR 0010) | — | none (text-only reply to the model) |
| `update_cart` | Internal — emits an intent, never calls Shopify (ADR 0010) | — | `cart_action` |
| `search_shop_policies_and_faqs` | Storefront MCP | 900 s | `policy_answer` |
| `get_order_status` | Customer Account MCP (OAuth) | — | `order_tracking` / `auth_required` |
| `get_most_recent_order_status` | Customer Account MCP (OAuth) | — | `order_tracking` / `auth_required` |
| `start_checkout` | Internal — emits an intent, never calls Shopify (ADR 0010) | — | `checkout_action` |
| `suggest_quick_replies` | Internal | — | `quick_replies` |
| `suggest_upsell` | Internal (`UpsellService`) — reads `context.cart` directly (ADR 0010) | — | `upsell_offer` |

### Tool argument schemas

```jsonc
// search_catalog
{ "query": "tarot decks", "limit": 6, "sort": "best_selling", "filters": { } }

// get_product_details   — `options` lets the AI select a variant by option labels
{ "product_id": "gid://shopify/Product/1", "options": { "Size": "M" } }

// get_cart   — no arguments; reads context.cart
{ }

// update_cart   — each variant_id must have been actually shown this
// conversation (search_catalog / get_product_details) or already be
// present in context.cart — see the Shown Variant Guard in ADR 0010
{
  "items": [
    { "action": "add", "variant_id": "gid://shopify/ProductVariant/11", "quantity": 1 },
    { "action": "update", "variant_id": "gid://shopify/ProductVariant/22", "quantity": 3 },
    { "action": "remove", "variant_id": "gid://shopify/ProductVariant/33" }
  ]
}

// search_shop_policies_and_faqs
{ "query": "what is your return policy?" }

// get_order_status   — replies auth_required if customer not signed in
{ "order_number": "1234" }

// get_most_recent_order_status
{ }

// start_checkout   — no arguments; navigates to the theme's own /checkout
{ }

// suggest_quick_replies   — 2 to 5 short strings, ≤40 chars each
{ "replies": ["Tell me more", "Add to cart", "Show similar"] }

// suggest_upsell   — no arguments; reads context.cart
{ }
```

### Tool dispatch caveats

- **MCP rate limit:** A per-session bucket caps MCP calls at 60/min (cache key `ai:rate:{session}:mcp`). On overflow, the executor emits one `type:text` chunk ("I'm getting too many requests — give me a moment and try again.") and returns an error result to OpenAI.
- **Caching:** Read-side catalog/policy tools are cached under `ai:mcp:{tool}:{shop}:{md5(args)}`. Cart/order tools are NEVER cached.
- **Customer auth:** When `get_order_status` / `get_most_recent_order_status` runs without a valid `ai_customer_sessions` row (or the token returns `401`), the executor emits a `type:auth_required` chunk carrying `oauth_start_url` and returns `auth_required` status to OpenAI so the assistant's next text turn explains.

---

## SSE Chunk Types

Every SSE `data:` line is a JSON object with a `type` discriminator. Strict shape per type:

| `type` | Payload | Notes |
|---|---|---|
| `text` | `{ "content": string }` | Token delta from OpenAI. Append directly to the active assistant bubble. |
| `products` | `{ "products": ProductCard[] }` | Carousel from `search_catalog`. |
| `product_detail` | `{ "product": ProductDetail }` | In-chat product card with variant picker. |
| `cart_action` | `{ "items": [{ "action": "add"\|"update"\|"remove", "variant_id": string, "quantity": int }] }` | An intent from `update_cart`, not an executed mutation — call your theme's own `/cart/add.js` / `/cart/change.js` with these values (ADR 0010). No `cart_state` chunk exists to await. |
| `policy_answer` | `{ "answer": string, "citations": [{ "title": string, "url": string }] }` | Render with citation chips. |
| `order_tracking` | `{ "order_tracking": OrderTracking }` | See `OrderTrackingDTO` for status enum. |
| `order_list` | `{ "orders": OrderSummary[] }` | Reserved for future order-history flow. |
| `quick_replies` | `{ "replies": string[] }` | 2–5 tap-to-send chips. |
| `upsell_offer` | `{ "upsells": UpsellProduct[], "free_shipping_gap": number\|null, "threshold": number }` | Render after add-to-cart. |
| `checkout_action` | `{ "path": "/checkout" }` | An intent from `start_checkout` — navigate the browser there directly (ADR 0010). No Shopify-hosted checkout URL is resolved. |
| `auth_required` | `{ "reason": "customer_account", "oauth_start_url": string }` | Open OAuth start URL in a popup. |
| `error` | `{ "message": string, "code": string }` | Mid-stream fault. Show fallback UI; stream ends. |
| `done` | `{ "done": true }` | Final marker. Always followed by a `data: [DONE]` sentinel. |

### DTO references

| Type alias above | Class | Path |
|---|---|---|
| `ProductCard` | `ProductRecommendationDTO::toMcpChunk()` | `app/DTOs/Chat/ProductRecommendationDTO.php` |
| `ProductDetail` | `ProductDetailDTO::toArray()` | `app/DTOs/Chat/ProductDetailDTO.php` |
| `OrderTracking` | `OrderTrackingDTO::toArray()` | `app/DTOs/AI/OrderTrackingDTO.php` |
| `OrderSummary` | `OrderSummaryDTO::toArray()` | `app/DTOs/Chat/OrderSummaryDTO.php` |
| `UpsellProduct` | `UpsellSuggestionDTO::toArray()` | `app/DTOs/Sales/UpsellSuggestionDTO.php` |

---

## Rate Limiter Summary

All limiters are registered in `App\Providers\AppServiceProvider::configureRateLimiters()`.

| Limiter Name | Limit | Key |
|---|---|---|
| `ai-chat-message` | 20/min | `session_id` (falls back to IP) |
| `ai-chat-stream` | 30/min | `session_id` (falls back to IP) |
| `ai-triggers` | 30/min | IP address |
| `ai-triggers-event` | 60/min | `session_id` |
| `ai-lead-capture` | 5/min | `session_id` |
| `ai-upsell` | 20/min | `session_id` |
| `ai-knowledge` | 30/min | IP address |
| `ai-analytics-event` | 120/min | `session_id` |
| `ai-oauth-start` | 10/min | IP address |
| `ai-mcp` | 60/min | `session_id` (in-app, used by tool executor) |

Endpoints not listed above inherit the global limiter (60/min per IP). Order tracking via `GET /api/v1/ai/orders/track` was removed in Phase 5 — order data is now fetched on-demand by the `get_order_status` / `get_most_recent_order_status` function tools running against the Shopify Customer Account MCP.
