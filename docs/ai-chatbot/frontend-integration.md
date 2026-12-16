# AI Sales Agent — Frontend Integration Brief

Hand this file to the frontend agent. It covers everything they need to wire the chat widget against the backend that was just built (Phases 1–6).

**Base URL:** `https://{your-domain}/api/v1/ai` (**Localhost URL:** http://scott-stonebridge-mobile-api.test/)

---

## What changed since the old chatbot

| Old (Phase 1) | New (Phase 3–5) |
|---|---|
| SSE chunks shaped `{event: "delta", content}` | SSE chunks shaped `{type: "text", content}` (new discriminator) |
| Single `init` / `delta` / `done` / `error` events | 12 typed chunks — products, product_detail, cart_action, policy_answer, order_tracking, quick_replies, upsell_offer, checkout_action, auth_required, text, error, done |
| `GET /api/v1/ai/orders/track?email=…` | Tool-driven via SSE — model invokes `get_order_status` over Customer Account MCP |
| No customer auth | Shopify Customer Account API via PKCE OAuth popup |
| No live product / cart / policy data | OpenAI function-calling — backend orchestrates 11 tools |

---

## Endpoints the widget needs

### 1. Start a session
`POST /api/v1/ai/chat/start`

Body: `{ shop_domain, page_type?, locale?, shopify_customer_id?, metadata? }`
Returns `{ session_id, welcome_message?, widget_config }`. Cache the `session_id` for the page lifetime.

### 2. Send a streaming message
`POST /api/v1/ai/chat/stream/{session_id}`

Body: `{ message, context }`
Response: `Content-Type: text/event-stream`, `X-Accel-Buffering: no`.

**Use `fetch` + `ReadableStream` — not `EventSource`** (we POST a body).

```ts
const res = await fetch(`/api/v1/ai/chat/stream/${sessionId}`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', Accept: 'text/event-stream' },
  body: JSON.stringify({ message, context }),
});

const reader = res.body!.getReader();
const decoder = new TextDecoder();
let buffer = '';

while (true) {
  const { value, done } = await reader.read();
  if (done) break;
  buffer += decoder.decode(value, { stream: true });

  let nl;
  while ((nl = buffer.indexOf('\n\n')) !== -1) {
    const block = buffer.slice(0, nl);
    buffer = buffer.slice(nl + 2);

    for (const line of block.split('\n')) {
      if (!line.startsWith('data: ')) continue;
      const payload = line.slice(6);
      if (payload === '[DONE]') return;
      handleChunk(JSON.parse(payload));
    }
  }
}
```

### 3. Customer Account OAuth (popup flow)

| Step | Endpoint |
|---|---|
| Open in popup | `GET /api/v1/ai/oauth/customer/start?session_id={sid}&shop_domain={shop}` — 302 to Shopify |
| Poll for completion | `GET /api/v1/ai/oauth/customer/status?session_id={sid}` → `{ authenticated, expires_at? }` |
| Listen for popup close | `window.addEventListener('message', e => e.data?.type === 'scs_oauth_done' && refresh())` |

Flow: tap "Sign in" → `window.open(startUrl, '_blank', 'width=500,height=700')` → on `scs_oauth_done` message, re-fetch status, then retry the original chat turn. The backend will return `auth_required` again until the token is persisted.

### 4. Other existing endpoints
Unchanged — `GET /chat/history/{session}`, `POST /chat/end`, `POST /chat/escalate`, `POST /leads/capture`, `POST /analytics/event`, `GET /triggers/{shop_domain}`. See `api-reference.md` for full payloads.

---

## SSE chunk catalogue

Every `data:` line is independent JSON with a `type` discriminator. Render rules below.

### `text`
```json
{ "type": "text", "content": "Here are some decks I think you'll like." }
```
Token delta from OpenAI. Append directly to the **active** assistant bubble.

### `products`
```json
{
  "type": "products",
  "products": [
    {
      "id": "gid://shopify/Product/1",
      "variant_id": "gid://shopify/Variant/11",
      "title": "The Fool Tarot",
      "handle": "the-fool-tarot",
      "image": "https://cdn.shopify.com/p1.jpg",
      "price_minor_units": 2499,
      "currency": "GBP"
    }
  ]
}
```
Render as a horizontal carousel of product cards. Format price with `Intl.NumberFormat` — `price_minor_units / 100`. Tap → ask "tell me more about {title}" → backend will fetch detail.

### `product_detail`
```json
{
  "type": "product_detail",
  "product": {
    "id": "gid://shopify/Product/9",
    "title": "Crystal Ball",
    "handle": "crystal-ball",
    "description_html": "<p>Genuine quartz.</p>",
    "images": [{ "url": "...", "alt": "front" }],
    "variants": [
      {
        "id": "v1", "title": "Small", "price_minor_units": 4900,
        "available": true, "sku": "CB-S",
        "options": { "Size": "S" }
      }
    ],
    "price_minor_units": 4900,
    "currency": "GBP",
    "vendor": "SSB",
    "tags": ["divination"]
  }
}
```
Full product card with a variant picker. Sanitize `description_html` before injecting.

### `cart_action` (as of ADR 0010 — replaces the old `cart_state` chunk)
```json
{
  "type": "cart_action",
  "items": [
    { "action": "add", "variant_id": "gid://shopify/ProductVariant/11", "quantity": 2 },
    { "action": "remove", "variant_id": "gid://shopify/ProductVariant/22", "quantity": 0 }
  ]
}
```
The chatbot no longer creates or mutates a Shopify cart itself — the storefront's own cart (whatever `/cart.js` currently returns) is the single source of truth, and there is no other cart for the chatbot to keep in sync with. For each entry, call the theme's native Ajax Cart API directly:
- `add` → `POST /cart/add.js`
- `update`/`remove` → `POST /cart/change.js` (quantity `0` for `remove`)

`variant_id` may arrive as a GraphQL GID (`gid://shopify/ProductVariant/123`) — strip the prefix to get the bare numeric id these endpoints expect (`variant_id.split('/').pop()`). After the Ajax call resolves, update your own cart badge/UI from *its* response — do not wait for or expect any further chunk from the chatbot confirming the mutation; the model has already replied to the customer optimistically. If the Ajax call itself fails (out of stock, invalid variant), show that through whatever error UI your theme already uses for a normal add-to-cart failure — it isn't a chat-specific error.

### `checkout_action` (as of ADR 0010 — replaces the old `checkout_link` chunk)
```json
{
  "type": "checkout_action",
  "path": "/checkout"
}
```
Navigate the browser to this path — the theme's standard checkout entry point for whatever cart currently exists. No cart id or lookup involved.

### `policy_answer`
```json
{
  "type": "policy_answer",
  "answer": "Returns within 30 days.",
  "citations": [
    { "title": "Refund Policy", "url": "https://demo/policies/refund" }
  ]
}
```
Citation chips below the text. Open URL in a new tab on tap.

### `order_tracking`
```json
{
  "type": "order_tracking",
  "order_tracking": {
    "order_number": "1234",
    "status": "in_transit",
    "tracking_number": "1Z999",
    "tracking_url": "https://ups/track",
    "carrier": "UPS",
    "estimated_delivery": "2026-05-22",
    "ship_to_city": "London"
  }
}
```
`status` enum: `processing | in_transit | shipped | delivered | cancelled | unfulfilled`. Show a status pill + tracking link.

### `order_list`
```json
{ "type": "order_list", "orders": [{ "order_number": "1234", "status": "delivered", "total_minor_units": 1250, "currency": "GBP", "created_at": "2026-01-02" }] }
```
Reserved — not yet emitted in v1.

### `quick_replies`
```json
{ "type": "quick_replies", "replies": ["Tell me more", "Add to cart", "Show similar"] }
```
2–5 tap chips. Tap → send the chip text as the next user message.

### `upsell_offer`
```json
{
  "type": "upsell_offer",
  "upsells": [{ "id": "...", "title": "...", "handle": "...", "image_url": "...", "price": "9.99", "currency": "GBP", "available": true }]
}
```
Render an upsell / cross-sell product grid under the latest assistant bubble. No free-shipping / threshold UI — product cards only.

### `auth_required`
```json
{
  "type": "auth_required",
  "reason": "customer_account",
  "oauth_start_url": "https://app.tld/api/v1/ai/oauth/customer/start?session_id=…&shop_domain=…"
}
```
Open the popup: `window.open(oauth_start_url, 'scs_oauth', 'width=500,height=700')`. The next assistant `text` chunk will tell the user to sign in — render both.

### `error`
```json
{ "type": "error", "message": "AI provider error", "code": "ai_service_unavailable" }
```
Mid-stream fault — show a fallback bubble; stream ends.

### `done`
```json
{ "type": "done", "done": true }
```
End of the turn. Always followed by `data: [DONE]` (treat both as terminators).

---

## Request `context` envelope

Send this on every `/chat/stream` POST. Pull values from the storefront page:

```jsonc
{
  "page_type": "home" | "product" | "collection" | "cart" | "search" | "account" | "blog" | "page" | "unknown",
  "shop_domain": "demo.myshopify.com",
  "currency": "GBP",
  "locale": "en",
  "product": { "id": "gid://…/Product/1", "handle": "the-fool-tarot", "title": "…" },  // on product pages
  "cart":    { "id": "gid://…/Cart/abc", "item_count": 2, "total_price": "64.50", "currency": "GBP", "items": [ /* /cart.js shape */ ] },
  "customer": { /* optional */ },
  "recently_viewed": ["gid://…/Product/1", "gid://…/Product/2"]
}
```

Send the full `cart` object — `items`, `total_price`, `currency`, `item_count` — on every message, pulled fresh from `/cart.js`. `get_cart`, `suggest_upsell`, and `update_cart`'s shown-variant guard all read this snapshot directly (ADR 0010); `cart.id` itself is no longer used for anything (no Shopify cart is created or looked up), but keep sending it for forward compatibility.

---

## State machine

```
   ┌──────────────┐
   │ idle / chat  │
   └──────┬───────┘
          │ user submits message
          ▼
   ┌──────────────┐  text                ┌─────────────────┐
   │  streaming   ├─────────────────────►│ append assistant│
   └──────┬───────┘                      │ bubble          │
          │ products / product_detail    └─────────────────┘
          │ cart_action / policy_answer
          │ order_tracking / order_list
          │ quick_replies / upsell_offer
          │ checkout_action
          │           ▼
          │     render rich card
          │
          │ auth_required
          │ ─► open OAuth popup; on `scs_oauth_done`
          │     re-send the same user message
          │
          │ error
          │ ─► show fallback bubble; stream ends
          │
          │ done + [DONE]
          ▼
   ┌──────────────┐
   │ idle / chat  │
   └──────────────┘
```

A single turn can emit MANY non-text chunks before / between / after text deltas. Drive UI off `type`, not off ordering.

---

## Common gotchas

- **Don't use `EventSource`.** POST body carries the context envelope.
- **Don't reset the active assistant bubble on a non-text chunk.** Text + cards interleave.
- **The chatbot never mutates the cart itself.** `cart_action` is an instruction, not a result — execute it against your own theme's `/cart/add.js` / `/cart/change.js` and update your cart strip from *that* response (ADR 0010). There is no `cart_state` chunk to listen for anymore.
- **OAuth popup is async.** The original message that triggered `auth_required` must be re-sent after `scs_oauth_done`. The model will re-invoke the order tool now that the token exists.
- **Prices are in minor units (`price_minor_units`, `subtotal_minor_units`, `line_price_minor_units`).** Always divide by 100 for display.
- **MCP rate limit (60 tool calls / min / session).** When tripped, the backend emits one `text` chunk explaining; no other chunk type follows.
- **`get_most_recent_order_status` takes no args.** Surface the latest order without asking for a number — the user said "where is my order?".

---

## Reference

- Backend canonical: `docs/ai-chatbot/api-reference.md`
- Chunk types (source of truth): `App\Services\AI\Streaming\ChunkEmitter`
- Tool registry: `App\Services\AI\Tools\ToolDefinitions`
- DTO shapes: `app/DTOs/Chat/*`, `app/DTOs/AI/OrderTrackingDTO.php`
