# Frontend — Variants, Options & Image Gallery

Backend now sends the **full** variant + option + image set on both the `products` (listing carousel) chunk and the `product_detail` chunk. Verified live against the real Storefront API.

All new fields are **additive** — every field the frontend already reads (`image`, `variant_id`, `price_minor_units`, `currency`, `title`, `handle`) is unchanged. You can ship the render changes incrementally without breaking the current cards.

---

## What changed in the chunks

### `products` chunk — each item in `products[]`

```jsonc
{
  "id": "gid://shopify/Product/123",
  "variant_id": "gid://shopify/ProductVariant/456",  // first/default variant (unchanged)
  "title": "17 Various Natural Guardian Angel Crystals",
  "handle": "17various-natural-guardian-angel-crystal",
  "image": "https://cdn.shopify.com/.../front.jpg",    // first image (unchanged)
  "price_minor_units": 949,                            // unchanged
  "currency": "GBP",                                   // unchanged

  // NEW (all additive):
  "images": [{ "url": "https://...", "alt": "..." }],  // full gallery
  "available": true,
  "has_variants": true,                                 // false = no real variants
  "options": [{ "name": "Crystal", "values": ["Malachite", "Obsidian", "..."] }],
  "variants": [
    {
      "id": "gid://shopify/ProductVariant/456",
      "title": "Malachite",
      "price_minor_units": 949,
      "available": true,
      "options": { "Crystal": "Malachite" },
      "image": "https://cdn.shopify.com/.../malachite.jpg"  // may be null
    }
  ]
}
```

### `product_detail` chunk — `product`

```jsonc
{
  "id": "...", "title": "...", "handle": "...",
  "description_html": "...",
  "images": [{ "url": "...", "alt": "..." }],          // full gallery
  "price_minor_units": 949, "currency": "GBP",
  "vendor": "...", "tags": ["..."],

  // NEW:
  "options": [{ "name": "Crystal", "values": ["Malachite", "..."] }],
  "has_variants": true,
  "variants": [
    { "id": "...", "title": "Malachite", "price_minor_units": 949,
      "available": true, "sku": "...", "options": { "Crystal": "Malachite" },
      "image": "https://..." }
  ]
}
```

---

## Rules for the frontend

1. **`has_variants === false` → hide the variant picker entirely.** No "Default title" / "Default Title" selector. Use the single `variant_id` directly for Add to cart. (Backend already strips Shopify's synthetic default option, so you will never receive a real option to show in this case.)

2. **`has_variants === true` → render one selector per `options[]` group** (e.g. a "Crystal" dropdown/chips with its `values`). When the user picks a combination, find the matching entry in `variants[]` by comparing its `options` map, and:
   - use that variant's `id` for Add to cart,
   - show that variant's `price_minor_units`,
   - disable / grey out the option if its variant has `available === false`.

3. **Per-variant image:** when a variant is selected and `variant.image` is set, swap the main image to it. Otherwise keep the gallery image.

4. **Image gallery + auto-slide:** render `images[]` as a slider in both the listing card and the detail view; auto-advance (~3s, pause on hover). Fall back to the single `image` field when `images[]` is empty.

5. **Price:** integer **minor units** — divide by 100 and format with `currency`.

---

## Simple, non-breaking implementation prompt

> Update the chat product card and product detail components to use the new optional fields, without changing any existing behaviour.
>
> 1. **Image slider (additive):** if `item.images` is a non-empty array, render it as a small auto-advancing slider (3s interval, pause on hover, dots/arrows optional). If `images` is missing or empty, render the existing single `item.image` exactly as today. Do not remove the current `image` handling.
>
> 2. **Variant picker (guarded):** only when `item.has_variants === true` AND `item.options` is non-empty, render a selector for each option group (`options[].name` with `options[].values`). On selection, pick the matching object from `item.variants` (match every key/value in its `options` map) and use its `id` as the variant id, its `price_minor_units` for the price, and its `image` for the main image when present. When `has_variants` is false or missing, behave exactly as today (single variant, no picker, never show "Default title").
>
> 3. **Add to cart:** keep the current synthetic-message format. Just feed it the **selected** variant id when a picker exists, otherwise the existing `variant_id`. Always include the full `gid://shopify/ProductVariant/...` and `quantity`.
>
> 4. Treat every new field as optional with a safe fallback so older cached chunks still render. No changes to networking, the SSE parser, or any other chunk type.

---

## Deploy note

These are **backend** changes in this repo — push to the live host (24livehost) so the widget on scottstonebridge.com receives the enriched chunks. The frontend lives in a separate repo and renders this data.
