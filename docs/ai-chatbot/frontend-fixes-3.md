# Frontend Fixes — Round 3 (post live Chrome manual UX run)

After Round 2 fixes deployed, I drove the **live widget** on https://scottstonebridge.com via Chrome MCP. Recorded screenshots + network + DOM at each step. Backend chunks are CORRECT (verified by `curl` and by Chrome network panel). All issues below are FE-side rendering / event wiring.

> Tracking IDs continue from Round 2 (`F1`–`F10`). New ones are `G1`–`G6`.

---

## G1 — Add-to-Cart sends ambiguous synthetic message → model invents variant id → cart fails

**Live trace:**
- Click "Add to cart" on Year Ahead Insight Bundle product_detail card.
- Network: POST `/api/v1/ai/chat/stream/{sid}` body roughly "Add Year Ahead Insight Bundle to cart".
- Backend `update_cart` upstream Shopify rejected: `The merchandise with id gid://shopify/ProductVariant/32096498047679 does not exist.` — model hallucinated a variant id because the synthetic message had none.

**Fix (frontend):**
```ts
// ProductDetailCard.vue add-to-cart handler
function onAddToCart() {
  const v = selectedVariant ?? product.variants[0];
  chatWidget.sendSynthetic(
    `Add 1 of ${product.title} to my cart (product_variant_id ${v.id}, quantity 1).`
  );
}
```
Key points:
- ALWAYS embed the full GID `gid://shopify/ProductVariant/…` in the synthetic message.
- Add explicit `quantity 1` so model doesn't guess.
- If `selectedVariant` is null and variants > 1 → show inline error "Pick a size/option first" instead of firing.

Same pattern needed for:
- `ProductCard` quick-add (if exists)
- `UpsellCarousel.addToCart`
- Any "Buy now" CTAs

**Backend already** has fallback to repair non-GID args, but it can't repair a hallucinated GID that points to a different shop's variant.

---

## G2 — Lead-capture "Stay in the loop" form renders mid-chat after every assistant turn

**Live observation:** every screenshot post-cart, post-detail, post-policy had the "Stay in the loop" email/first-name form jammed below the latest message. It shoves real chat content (Add-to-cart button, citations) off the visible area.

**Why this matters:** when I tried `scroll_to ref_3128` (Add-to-cart button), the form was on top of it. Click went through to the form's email input, not the button.

**Fix:**
- Render lead capture **at most ONCE** per session — after `chatStore.userMessageCount >= 3` OR after a specific high-intent intent (`order_tracking`, `recommendation`).
- Make it dismissable. `Maybe later` → set `localStorage.scs_lead_dismissed_at = now()`; suppress for 7 days.
- Never render inline between assistant chunks. Render as a sticky banner ABOVE the input field OR as a one-time chat bubble that auto-collapses to "📧 Get £10 off email →" link after first render.

---

## G3 — 503 on stuck sessions — no auto-recover

**Live trace:** session `0c079d14-…` worked initially (search, detail, cart add). After ~4 turns, backend returned **503** for ALL subsequent POSTs to `/api/v1/ai/chat/stream/{sid}`. UI kept retrying same broken session.

**Backend root cause:** that session accumulated too many MCP tool errors (Shopify cart variant rejected, invalid id, etc.) — tool loop exited with `AIServiceUnavailableException` cascaded to 503. Won't recover until session restarts.

**Fix (frontend):**
```ts
async function doStream() {
  const res = await fetch(`/api/v1/ai/chat/stream/${sessionId}`, /* ... */);
  if (res.status === 503 || res.status === 429) {
    // Wipe session + cart + re-start
    const fresh = await api.startSession();
    chatStore.session_id = fresh.session_id;
    chatStore.history = [];
    cartStore.reset();
    // Replay the user message ONCE
    return doStream();   // single retry
  }
  // ... existing stream parse
}
```
Show a transient toast "Refreshing chat…" so the user sees the recovery. Cap retries at 1 to avoid infinite loops.

---

## G4 — Variant picker not shown on single-variant products (cosmetic)

**Observed:** Year Ahead Bundle has 1 variant `Default Title`. Frontend correctly skips the picker (good), but there's no fallback "In stock" / "Out of stock" badge either, and no "Pick variant" hint when product DOES have multiple variants.

**Fix:**
- If `variants.length === 1`: render a small green dot + "In stock" / red dot + "Out of stock" badge based on `variants[0].available`.
- If `variants.length > 1`: render a `<select>` keyed by `variant.id` displaying `variant.title`. Default to first available. Disable Add-to-cart until a variant is picked.

---

## G5 — Policy answer renders citation chips but click does nothing (no URL)

**Backend behaviour:** Shopify's `search_shop_policies_and_faqs` MCP doesn't return source URLs. Backend now synthesises citations with empty `url:""`. Frontend currently renders them as clickable chips → tapping does nothing.

**Fix:** (re-affirms F3 from Round 2 — still not landed)
- Render `citations[]` entry as chip ONLY when `citation.url !== ""`.
- For entries with empty URL, render the question as a bold subhead before the answer paragraph instead.

**Bonus:** for the privacy/terms/refund/shipping topics, backend NOW also injects citations with REAL URLs (e.g. `https://scottstonebridge.com/policies/privacy-policy`). Those ARE clickable — surface them prominently.

---

## G6 — Each `policy_answer` chunk should append uniquely (not replace)

**Observed in persisted chat log:** user asked "what is the privacy policies of this store?" → bot replied "I couldn't find anything…" (cached from old broken session). Then user asked "what are the policies of this store?" → no new policy_answer chunk shown in chat — bubble showed the OLD failure.

**Likely cause:** chat store has a single `currentPolicyAnswer` slot that overwrites instead of appending. Each `policy_answer` chunk should become a NEW chat message with its own key.

**Fix:** treat every typed chunk as an immutable message in `chatStore.messages[]` keyed by `chunk_id = crypto.randomUUID()`. Render via `<MessageList>` keyed by id. No mutation of past messages.

---

## Restated Round-2 items still not landed

- **F1** — prices STILL £0 on FIRST page load until `chatStore.reset()` runs. Add the version-bump guard from F8 so old persisted messages are wiped on next deploy. Confirmed live: after I cleared `localStorage` manually, cards rendered with correct £31.11 / £18.99.
- **F3 / F10** — citation chips with empty URL still render as clickable. See G5.
- **F6** — cart-line `image: null` shows broken placeholder. Still present in cart_state chunk; ship a productStore cache lookup or a neutral icon.
- **F9** — typing indicator still missing during slow tool calls.

---

## Verification recipe (run after each FE fix)

```bash
# Backend chunk smoke — all should fire correctly:
SID=$(curl -s -X POST http://scott-stonebridge-mobile-api.test/api/v1/ai/chat/start \
  -H 'Content-Type: application/json' \
  -d '{"shop_domain":"scott-stonebridge.myshopify.com","page_type":"home","locale":"en"}' \
  | jq -r .data.session_id)

# Search → expect products chunk with prices + images
curl -s -N -X POST "http://scott-stonebridge-mobile-api.test/api/v1/ai/chat/stream/$SID" \
  -H 'Content-Type: application/json' -H 'Accept: text/event-stream' \
  -d '{"message":"show me tarot products","context":{"page_type":"home","shop_domain":"scott-stonebridge.myshopify.com","currency":"GBP","locale":"en"}}'

# Privacy policy → expect policy_answer with real URL citation
curl -s -N -X POST "http://scott-stonebridge-mobile-api.test/api/v1/ai/chat/stream/$SID" \
  -H 'Content-Type: application/json' -H 'Accept: text/event-stream' \
  -d '{"message":"privacy policy","context":{"page_type":"home","shop_domain":"scott-stonebridge.myshopify.com","currency":"GBP","locale":"en"}}'

# Add to cart with EXPLICIT variant id → expect cart_state with the real cart_id
curl -s -N -X POST "http://scott-stonebridge-mobile-api.test/api/v1/ai/chat/stream/$SID" \
  -H 'Content-Type: application/json' -H 'Accept: text/event-stream' \
  -d '{"message":"Add 1 of Year Ahead Insight Bundle to cart (product_variant_id gid://shopify/ProductVariant/57146193674623 quantity 1)","context":{"page_type":"home","shop_domain":"scott-stonebridge.myshopify.com","currency":"GBP","locale":"en"}}'
```

---

## Backend deltas that landed this round (no FE action)

- `ToolExecutor::handlePolicy` now fetches Storefront Policies via GraphQL when MCP returns no match — privacy / terms / refund / shipping queries return the **real published policy body** + a clickable URL citation. Cache TTL 1 h.
- `ToolExecutor::matchStorefrontPolicy` keyword router (privacy / data / cookie / GDPR / terms / TOS / agreement / refund / return / shipping / delivery).
- HTML-to-text helper strips Shopify's WYSIWYG `<p>`/`<br>`/`<li>` markup.
- `StorefrontApiClientInterface` injected into `ToolExecutor`.
- All other Round-2 backend changes still in place (handle→GID resolver, normaliseStorefrontArgs, McpEnvelope list-payload unwrap, etc.).
