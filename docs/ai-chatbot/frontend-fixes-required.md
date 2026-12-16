# Frontend Fixes Required — AI Sales Agent Widget

Hand this to the frontend Claude Code session. Live manual testing (Chrome, scottstonebridge.com) found UI-layer bugs in the existing chat widget. Backend chunks are correct — fix the renderer.

**Live evidence** (captured 26 May): see `storage/sse_*.txt` files in the repo for actual SSE bodies.

---

## Bug 1 — Product cards show `£0.00`

**Symptom:** every card in the products carousel renders price as `£0.00` even though backend sends real prices.

**Backend actual** (sample chunk):
```json
{
  "type": "products",
  "products": [
    {
      "id": "gid://shopify/Product/15598735065471",
      "variant_id": "gid://shopify/ProductVariant/57146193674623",
      "title": "Year Ahead Insight Bundle",
      "handle": "year-ahead-insight-bundle",
      "image": "https://cdn.shopify.com/s/files/.../f0523c34-d0b5-4857-b268-d2d7a851375b.webp",
      "price_minor_units": 3111,
      "currency": "GBP"
    }
  ]
}
```

**Fix:** card price MUST come from `price_minor_units / 100` formatted with `Intl.NumberFormat(locale, { style: 'currency', currency })`. The widget is probably reading a non-existent `price` field.

```ts
const fmt = new Intl.NumberFormat(locale, { style: 'currency', currency: card.currency });
const display = fmt.format(card.price_minor_units / 100);   // "£31.11"
```

Same rule for `cart_state.subtotal_minor_units`, `cart_state.items[].line_price_minor_units`, `product_detail.price_minor_units`, `product_detail.variants[].price_minor_units`, `upsell_offer.upsells[]` (DTO ships `price` as decimal string for that one — keep that path).

---

## Bug 2 — Product image hidden / always grey placeholder

**Symptom:** carousel cards never show product photos.

**Backend actual:** `image` field is now present (was `null` before fix; live SSE now ships valid Shopify CDN URLs). Cards must read `card.image` — render `<img src={card.image}>` with `loading="lazy"` and a placeholder for null.

For `product_detail`, use `product.images[0].url` (array of `{url, alt}`).

---

## Bug 3 — "View →" link does nothing useful

**Symptom:** tapping the View link on a card either goes to a 404 or no-ops.

**Behaviour required:**
- Tap → post a follow-up user message **into the chat** of shape `tell me more about {title} (product id {id})` — do NOT navigate the page.
- Backend will call `get_product_details` and emit a `product_detail` chunk → widget renders a full-card with variant picker.

```ts
function onProductTap(card: ProductCard) {
  sendMessage(`Tell me more about ${card.title} (product id ${card.id})`);
}
```

`card.id` is the full Shopify GID (`gid://shopify/Product/...`). Do not strip the prefix — the model needs it for the tool call.

---

## Bug 4 — `start_checkout` button never appears

**Symptom:** clicking on "Checkout" inside the chat just sends generic text.

**Fix on backend already shipped** — `start_checkout` is now synthesised from the live cart. Widget action:
- Whenever user taps a Checkout CTA, send `Take me to checkout` (or similar) **with the current `cart.id` in the request `context.cart.id`**.
- Backend will emit `checkout_link` chunk.
- Render as a primary button. On click: `window.open(chunk.checkout_url, '_blank')`. Do NOT navigate the parent window.

---

## Bug 5 — Cart strip not updating

**Symptom:** after add-to-cart, the persistent cart count + total stays at 0.

**Fix:** every `cart_state` chunk = source of truth. Last one wins. Replace local cart state with the chunk's `cart` object.

```ts
function onChunk(chunk) {
  if (chunk.type === 'cart_state') {
    cartStore.replace(chunk.cart);   // id, item_count, subtotal_minor_units, items[], checkout_url
  }
}
```

**Must also persist `cart.id` in widget state across turns**. Without it, the model loses track and may pick `get_cart` with a placeholder, returning `Invalid cart_id format`. The next request `context.cart.id` MUST be the most recent `cart.id` we have.

---

## Bug 6 — Auth-required popup not opening

**Symptom:** asking about an order does not open the Customer Account sign-in.

**Fix:** when chunk arrives:
```json
{ "type": "auth_required", "reason": "customer_account", "oauth_start_url": "https://app.tld/api/v1/ai/oauth/customer/start?session_id=…&shop_domain=…" }
```
- Open `oauth_start_url` in a popup (`window.open(url, 'scs_oauth', 'width=500,height=700')`).
- Listen: `window.addEventListener('message', e => e.data?.type === 'scs_oauth_done' && retryLastMessage())`.
- On success, re-send the original message — the backend will retry `get_order_status` with the persisted token.

---

## Bug 7 — Quick-reply chips not interactive

**Symptom:** chips render but tapping has no effect.

**Fix:** tapping a chip = send its text as the next user message.
```ts
function onQuickReply(text: string) {
  sendMessage(text);
}
```

---

## Bug 8 — Upsell card prices

**Symptom:** upsell cards show £0 the same as bug 1.

**Note:** the upsell DTO ships **`price` as a decimal string** (e.g. `"9.99"`) AND `currency`. Use that directly:
```ts
new Intl.NumberFormat(locale, { style: 'currency', currency: u.currency }).format(parseFloat(u.price));
```
This is the ONE chunk type that does not use `price_minor_units`. Reason: it predates the MCP refactor.

---

## Backend-side fixes already shipped this session

For your reference only — do NOT re-implement:

1. `SHOPIFY_MCP_UCP` env corrected from `/api/ucp/mcp` (404 → 422) to `/api/mcp`.
2. Mappers handle Shopify's actual MCP response shape: `result.content[0].text` is a **JSON string** wrapper that the backend now unwraps via `McpEnvelope::unwrap()`.
3. Money parsing: integer `amount` field → already in minor units; decimal string → multiplied ×100. Backend `priceMinor` switches.
4. `media[]` images extracted (top of product node) — image field now ships URLs.
5. Tool registry aligned with Shopify schema: `get_product` → `get_product_details`, dropped `lookup_catalog`, `update_cart` rewritten to use `add_items / update_items / remove_line_ids`, `start_checkout` synthesised from `get_cart`.
6. Backend normalises bare numeric product IDs into `gid://shopify/Product/{id}` GIDs (LLM sometimes drops the prefix).
7. Backend detects Shopify `isError: true` and surfaces it as `McpToolException`.
8. `cart_state` `messageForAi` now echoes the real `cart_id` back to the model so checkout/upsell follow-ups don't invent placeholders.
9. System prompt budget bumped 800 → 1600 tokens — previously the TOOL USAGE section was getting truncated.

---

## SSE chunk reference (authoritative)

| `type` | Notes |
|---|---|
| `text` | Append to active assistant bubble. |
| `products` | Carousel. Each card: `id, variant_id, title, handle, image, price_minor_units, currency`. |
| `product_detail` | Full card. See `app/DTOs/Chat/ProductDetailDTO.php`. |
| `cart_state` | Persistent cart strip. See `app/DTOs/Chat/CartStateDTO.php`. |
| `policy_answer` | `{answer (markdown — `**Q**\nA`), citations: [{title, url}]}`. URL may be empty (Shopify policy MCP omits sources). |
| `order_tracking` | Status pill + tracking link. |
| `quick_replies` | `replies[]` — 2–5 chips. |
| `upsell_offer` | `upsells[]` + `free_shipping_gap` + `threshold`. Note price field is decimal string, not minor units. |
| `checkout_link` | Primary CTA — open `checkout_url` in new tab. |
| `auth_required` | Popup OAuth URL. |
| `error` | Mid-stream fault. |
| `done` | Terminal marker. |

Final `data: [DONE]` sentinel always follows the `done` chunk — treat both as stream-end signals.

---

## Verification checklist

After implementing, test with these messages in order against the live widget:

1. **"show me sleep meditation products"** → expect `products` chunk with cards rendering with price + image.
2. **Tap a card** → expect `product_detail` chunk → variant picker + full description.
3. **"add Year Ahead Insight Bundle to my cart"** → expect `cart_state` → cart strip updates to 1 item, £31.11.
4. **"what is your return policy?"** → expect `policy_answer` → markdown body + Q chips below.
5. **"where is my order?"** → expect `auth_required` → popup opens.
6. **(After sign-in)** → expect `order_tracking` → status pill.
7. **"Take me to checkout"** → expect `checkout_link` → big Checkout button → opens Shopify hosted checkout in new tab.

Use the network panel + the in-page widget side by side. Every visible bug should now have the correct chunk arriving from the backend.
