# Frontend Fixes — Round 2 (post-MCP-schema-alignment)

After backend hardening (handle→GID resolver, Shopify MCP shape unwrap, real `media[]`/`price_range` mapping, Customer OAuth bridge), manual testing on the live store still showed UX bugs that belong on the **frontend** side. Backend now emits the documented chunks correctly — verify with the curl recipe at the bottom before each fix.

> **Canonical chunk shapes** live in `docs/ai-chatbot/frontend-integration.md`. This file lists ONLY the deltas to wire up.

---

## F1 — Prices still render £0.00 in some carousels

**Observed (screenshot):** chat carousel and main page grid both showed `£0.00` on every card even after B1 minor-units fix.

**Root cause likely:** carousel inside chat still uses an old typed cache (`price` string) or a stale `products` chunk left over from before `chat.reset()` ran. Backend now emits both `price_minor_units` (int) AND `currency` consistently — verified with curl below.

**Fix checklist:**
1. After deploy, force a one-time `chatStore.reset()` on page load to wipe persisted session messages whose `ProductRecommendation` rows still carry the old `price`/`variantId` keys.
2. Confirm `ProductCard.vue` reads `card.price_minor_units` (NOT `card.price`). Format with:
   ```ts
   new Intl.NumberFormat(locale ?? 'en-GB', { style: 'currency', currency: card.currency ?? 'GBP' })
     .format((card.price_minor_units ?? 0) / 100)
   ```
3. Guard against `price_minor_units == null` (returned only when Shopify ships an empty variant) — show "Price on request" instead of `£0.00`.
4. Apply the same change to `UpsellCarousel`, `ProductGrid` and ANY ad-hoc product renderer (search filter / "recently viewed" strip).

---

## F2 — Product-detail card has no "Add to cart" CTA

**Observed (screenshot):** even when `product_detail` chunk arrives, the rendered card is text-only — no variant picker, no add-to-cart button.

**Fix:**
- Render `product.variants[]` as a `<select>` (skip when length === 1). Default to first `available: true` variant.
- Below the picker render an **Add to cart** button:
  ```ts
  onAddToCart(variant) {
    chatWidget.sendSynthetic(`Add 1 of ${product.title} variant ${variant.id} to my cart`);
  }
  ```
- Add a secondary **View on site** link → `window.open(`https://${shop}/products/${product.handle}`, '_blank')`.

---

## F3 — Policy answers render question titles as plain chips (not clickable links)

**Observed (screenshot 3):** chips show `?` suffix and behave as buttons that send the question text back as a new user message — they should NOT.

**Backend behaviour:** `policy_answer.citations[]` carries `{title, url}`. Shopify's policy MCP does NOT return source URLs for FAQ entries, so backend emits `url: ""` for synthesised citations. Frontend should:
- **Skip the chip entirely** when `citation.url` is empty (just render `title` as bold above the answer paragraph if you want).
- Render `<a target="_blank" rel="noopener">` ONLY when `url !== ""`.
- Stop emitting `select(text)` on policy chips — they aren't quick-replies.

Current frontend treats any string list as `quick_replies` — that's the bug. Separate the rendering:
| Chunk | Renders as |
|---|---|
| `policy_answer.citations` (with `url`) | Anchor chip, target=_blank |
| `policy_answer.citations` (no `url`) | Just a heading above the answer |
| `quick_replies.replies` | Tap-to-send chips |

---

## F4 — "Tell me more about {handle}" sometimes returns "I couldn't find a product"

**Observed (screenshot 2):** user typed handle `year-ahead-insight-bundle` → bot replied "I couldn't find a product named …".

**Backend fix shipped:** `ToolExecutor::resolveProductIdFromQuery` now does a `search_catalog` round-trip when the model passes a non-GID `product_id` and substitutes the first match's GID. Verified live with a fresh curl turn — returns `product_detail` chunk.

**Frontend nothing to change**, but **clear the chat session** to drop the cached failure response.

---

## F5 — Quick reply chips for "what is the privacy policy of your store?" route into the wrong handler

**Observed:** chips like "What is the return policy?" appear with a trailing `↗` glyph and look clickable but emit synthetic messages back into the chat — confusing.

**Fix:** see F3 — only `quick_replies` chunks should yield tappable chips. Citation entries from `policy_answer` are reference links, not user actions.

---

## F6 — Cart add fires "Invalid id: gid://shopify/ProductVariant/…" intermittently

**Observed (log):** `update_cart` returned `MCP tool error: Invalid id: gid://shopify/ProductVariant/57146193674623` on a session that previously succeeded with the same variant.

**Cause:** the frontend kept reusing an old `cart_id` after the upstream Shopify cart was wiped (cart TTL ~14 days, OR variant inventory dropped to 0). Backend's `update_cart` then rejected the line because Shopify lost the cart context.

**Fix:**
- On every `cart_state` chunk, persist `cart.id` to `localStorage` AND `sessionStorage` (already done per B5).
- When `update_cart` returns the SSE chunk `type:error` with body matching `Invalid id` or `Invalid cart_id`, **clear the persisted cart_id** and re-send the user's original "add to cart" message — backend will create a fresh cart.
- Show a transient toast "Refreshing cart…" so the user sees the recovery.

---

## F7 — `image: null` on cart line items shows a broken-image placeholder

**Cause:** Shopify cart-line `merchandise.image` isn't included in the cart MCP response — image only ships in `search_catalog` / `get_product_details`.

**Fix:**
- When rendering a cart line whose `image === null`, look up the variant in `productStore` (populated by recent `products` / `product_detail` chunks) and use the cached image.
- Fallback: a neutral product silhouette icon. Never render a broken `<img>`.

---

## F8 — Old chat history still mis-renders (number IDs)

Frontend report flagged this as out-of-scope. **Make it scope:**
- On version bump (after deploy), call `chatStore.reset()` once via a guard:
  ```ts
  const STORE_VERSION = 'v2-2026-05-26';
  if (localStorage.getItem('scs_store_version') !== STORE_VERSION) {
    chatStore.reset();
    cartStore.reset();
    localStorage.setItem('scs_store_version', STORE_VERSION);
  }
  ```

---

## F9 — Spinner / loading state during slow tool calls

**Observed:** when backend takes 4–8 s on a tool call (typical for MCP + OpenAI loop), the chat shows the user message + an empty assistant bubble. User retries, dups the request.

**Fix:**
- Show a `…thinking` typing-indicator the moment the user submits, until first `text` / `products` / `product_detail` / `cart_state` chunk arrives.
- Disable the send button while a stream is in-flight.

---

## F10 — Citation chip with `url: ""` should never render

(Already covered by F3 — calling out separately because the bug appears on EVERY policy answer.)

---

## Verification recipe

Run after each frontend fix lands:

```bash
SID=$(curl -s -X POST "http://scott-stonebridge-mobile-api.test/api/v1/ai/chat/start" \
  -H "Content-Type: application/json" \
  -d '{"shop_domain":"scott-stonebridge.myshopify.com","page_type":"home","locale":"en"}' \
  | jq -r .data.session_id)

# Search → must emit `products` with non-zero `price_minor_units`
curl -s -N -X POST "http://scott-stonebridge-mobile-api.test/api/v1/ai/chat/stream/$SID" \
  -H "Content-Type: application/json" -H "Accept: text/event-stream" \
  -d '{"message":"show me tarot products","context":{"page_type":"home","shop_domain":"scott-stonebridge.myshopify.com","currency":"GBP","locale":"en"}}'

# Detail by handle (backend resolves to GID) → must emit `product_detail`
curl -s -N -X POST "http://scott-stonebridge-mobile-api.test/api/v1/ai/chat/stream/$SID" \
  -H "Content-Type: application/json" -H "Accept: text/event-stream" \
  -d '{"message":"Tell me more about year-ahead-insight-bundle","context":{"page_type":"home","shop_domain":"scott-stonebridge.myshopify.com","currency":"GBP","locale":"en"}}'

# Policy → must emit `policy_answer` with `citations` (some `url: ""`)
curl -s -N -X POST "http://scott-stonebridge-mobile-api.test/api/v1/ai/chat/stream/$SID" \
  -H "Content-Type: application/json" -H "Accept: text/event-stream" \
  -d '{"message":"what is the return policy?","context":{"page_type":"home","shop_domain":"scott-stonebridge.myshopify.com","currency":"GBP","locale":"en"}}'

# Order tracking (signed out) → must emit `auth_required`
curl -s -N -X POST "http://scott-stonebridge-mobile-api.test/api/v1/ai/chat/stream/$SID" \
  -H "Content-Type: application/json" -H "Accept: text/event-stream" \
  -d '{"message":"where is my order #1234?","context":{"page_type":"home","shop_domain":"scott-stonebridge.myshopify.com","currency":"GBP","locale":"en"}}'
```

Each turn's body should contain the chunk type listed in the comment. Grep with `grep -oE '"type":"[a-z_]+"' file.txt | sort | uniq -c`.

---

## Backend changes that landed this round (no frontend action required)

- `ToolExecutor::resolveProductIdFromQuery` — auto-resolves handle / slug / partial title to a GID via `search_catalog` before calling `get_product_details`. Solves F4.
- `normaliseStorefrontArgs` — promotes bare numeric ids to `gid://shopify/{Product|ProductVariant}/{n}` for `get_product_details` + `update_cart.add_items[]`.
- `ToolDefinitions::TOOL_GET_PRODUCT_DETAILS` const value bumped to Shopify's real name `get_product_details` (was `get_product`).
- `ProductMapper.extractImages` — now reads Shopify's `media[]` shape (filtered to `type:image`) PLUS top-level `image_url` and string `images[]` arrays. Resolves the image:null problem reported earlier.
- `ProductMapper.fromGetProduct` — handles `product_id`/`selectedOrFirstAvailableVariant`/`price_range.{min,max,currency}` shape that Shopify uses for `get_product_details`.
- `CartMapper` — reads `cost.subtotal_amount`/`cost.total_amount` and `total_quantity` so the live Shopify cart shape maps cleanly.
- `PolicyMapper` — handles the Q&A list shape `[{question,answer}]`; synthesises citations from questions (url is empty for these, see F3).
- `McpEnvelope::unwrap` — handles BOTH list and object payloads inside `content[0].text`.
- `handleCart` / `handleStartCheckout` — `messageForAi` now includes the real `cart_id` so the next LLM turn doesn't invent placeholder ids.
- `SALES_SYSTEM_PROMPT_MAX_TOKENS` default bumped 800 → 1600 so the TOOL USAGE block isn't truncated mid-rule.
- `start_checkout` is now an INTERNAL tool — synthesises `checkout_link` chunk from a `get_cart` round-trip (Shopify has no `start_checkout` MCP tool).
