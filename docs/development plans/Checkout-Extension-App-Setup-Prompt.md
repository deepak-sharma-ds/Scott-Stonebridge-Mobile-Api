# Shopify Checkout Extension — Setup Prompt (for the separate extension repo)

This is a self-contained handoff prompt. Copy this file (or its content) into
the new, separate repository for the checkout extension project — that repo
has no access to this backend's docs, so everything needed is inlined below
rather than linked.

## What this project is

Scott Stonebridge's shop sells personalized psychic-reading products. A
customer answers a product's questions today on the **product detail page**
(a Liquid form). The shop is now on **Shopify Plus**, and the goal is to move
that question-answering step into a **checkout UI extension**, so the
questions are answered at checkout instead of the PDP.

The questions themselves, the AI email-generation pipeline, and all product
configuration stay owned by a separate Laravel backend (a different repo).
This project's job is narrow: **render the right question fields at checkout
for reading products in the cart, and get the customer's answers attached to
the order** in a form the backend's existing purchase webhook can read.

## Step 1 (do this before writing any UI code): verify the write-back mechanism

The backend's existing purchase pipeline reads customer answers off each
Shopify order line item's **`properties[]`** array (the same mechanism the
current product-page Liquid form already uses — its rendered markup posts
`name="properties[Q1]"`, `name="properties[Q2]"`, etc., to the cart).

**Open question, unverified**: can a Shopify Plus **checkout UI extension**
write arbitrary custom values into a cart line item's `properties[]` the same
way the classic cart AJAX API (`/cart/add.js`, `/cart/change.js`) does? Or is
checkout-extension-writable data limited to **order-level checkout/cart
attributes** (`applyAttributeChange` or similar), which are not scoped to an
individual line item?

This matters because if only order-level attributes are writable at
checkout, an order containing more than one reading product can't
unambiguously attribute which answers belong to which product/line item —
the backend's `mapProperties()` webhook logic expects **per-line-item**
properties, not order-wide attributes.

Resolve this against Shopify's current extension API docs
(`checkout.cart-line-item.render` / whichever extension target ends up used —
API surface and target names change between API versions, so check the
version this project scaffolds against) before committing to an
implementation approach. If line-item `properties[]` genuinely isn't
writable from a checkout extension, stop and flag it back to the backend
team — the write-back contract below would need to change (e.g. to a
different per-line-item mechanism, or a backend-side change to parse
order-level attributes instead), and that's a joint decision, not one to make
unilaterally in this repo.

## Backend API this extension calls

**Public, unauthenticated, read-only.** No API key, no session token — the
backend team deliberately chose this because extension client code can't
hold a real secret anyway; it's protected by rate-limiting only (60
requests/min/IP as of this writing, tunable, not a value to hardcode
assumptions around).

```
GET {LARAVEL_BASE_URL}/api/v1/reading-products/{shopify_product_id}/questions
```

Call this whenever a reading product is added to the customer's cart (not
only once at final checkout review) — the intent is that the extension
learns per-product whether there's a question form to show as soon as the
product is in the cart.

### 200 — product is registered, active, has questions

```json
{
  "registered": true,
  "product": {
    "shopify_product_id": 7939025469614,
    "name": "Future Two Question Email Reading",
    "slug": "future-two-question-email-reading",
    "header_image": "https://.../header.jpg",
    "questions": [
      { "key": "Q1", "label": "What area of your future would you like guidance on? Please include any key background information, dates or people involved.", "type": "textarea", "required": true },
      { "key": "Q2", "label": "What else would you like Scott to look at? Please keep this to one clear question.", "type": "textarea", "required": true }
    ]
  }
}
```

`type` is either `text` (short factual answer) or `textarea` (open-ended,
render a multi-line field). `required` — if true, don't let the customer
submit without answering it.

### 200 — product is registered and active, but has **zero** questions

```json
{ "registered": true, "product": { "shopify_product_id": 8500000000000, "name": "...", "slug": "...", "header_image": "...", "questions": [] } }
```

This is a **valid, permanent state** — some reading products need no
personalization. Render nothing for this product; it is not an error and not
the same as "not found."

### 404 — not registered, paused, or unknown product id

```json
{ "registered": false }
```

Returned for three cases the backend deliberately makes indistinguishable:
the product was never registered with the backend, the admin has it manually
paused, or the id doesn't exist. In every case: render nothing for this
product, same as any other non-reading product in the cart. Don't treat this
as a network/API error — it's an expected, common response for the majority
of products in the store (only a curated subset of products are reading
products at all).

### Never assume beyond this shape

The response deliberately excludes the AI prompt template and any
email-only fields — don't expect them, and don't build UI that depends on
fields not listed above appearing later without a contract change.

## Answer write-back contract

Each answered question must be submitted as a cart line-item property named
by the question's `key` field **verbatim** — `properties[Q1]`,
`properties[Q2]`, etc. — not the label text, not a slugified label, not a
positional index unless it happens to equal the key. This is what the
backend's `mapProperties()`/`normalizeKey()` webhook logic matches against.
See **Step 1** above — confirm this is actually achievable from a checkout
extension before building against it.

## Behavioral expectations (agreed during backend design, apply here too)

- **Per product in cart, independently.** A cart can contain multiple reading
  products, each with its own question set; each product's answers must
  stay scoped to its own line item.
- **Graceful degradation.** If the backend API is slow or unreachable, don't
  block checkout on it — the backend intentionally accepted "checkout has a
  runtime dependency on this API" as a phase-1 trade-off (see the deferred
  item below), but that doesn't mean checkout should error out if the call
  fails. Fail soft: render nothing / let checkout proceed without the
  question form on a failed/timed-out fetch, rather than blocking the
  customer from completing an order.
- **Quantity > 1 of the same product**: out of scope for this phase, same
  limitation the existing PDP form already has (one shared answer set per
  line item regardless of quantity) — don't build special handling for it
  unless asked.

## Explicitly out of scope for this phase (don't build these)

- **24-hour expedited delivery** — a future phase, unrelated to this
  extension's job.
- **Pushing question schema to Shopify product metafields** — a possible
  future hardening step (would let checkout read Shopify-native metafield
  data instead of calling the Laravel API live, removing the checkout→backend
  runtime dependency) — not being built now. Don't build metafield-reading
  logic on spec.
- **A Shopify embedded admin app** for managing reading products from
  Shopify's side — a separate, later project. This extension only consumes
  the read API above; it has no admin/configuration responsibilities.
- **Editing question schema, prompt templates, or any product configuration**
  — all of that is authored in the Laravel admin panel, in the other repo.
  This extension is read-only against the API and write-only against cart
  line-item properties.

## Suggested first steps

1. Scaffold the extension (`shopify app generate extension`, pick the
   checkout UI extension template appropriate for a Plus-only, per-line-item
   or cart-level checkout block — confirm the right extension target against
   current Shopify docs for the CLI/API version this project targets).
2. Resolve **Step 1** above (line-item property write capability) before
   writing render logic.
3. Configure the extension's network-access allowlist
   (`shopify.extension.toml` or equivalent for the scaffolded version) to
   permit calls to the Laravel API's domain.
4. Implement: on each reading product detected in cart, call the API, render
   its question fields (or nothing, per the response shapes above), collect
   answers, write them back per the Answer Write-Back Contract.
5. Test against a Shopify dev store with the reading products' real
   `shopify_product_id`s registered on the backend side (ask the backend team
   to run the "Reading Catalog Sync" picker for the products you're testing
   with, or confirm which of the 9 already-live products to use for testing).

## Provenance

This prompt was generated from a grilling session on the backend repo
(`Scott-Stonebridge-Mobile-Api`, branch
`ds-email-reading-checkout-extension-automation`) — see that repo's
`docs/development plans/Email-Reading-Checkout-Extension-Automation.md` for
the full backend-side implementation plan, and
`docs/domain/email-reading-automation/CONTEXT.md` for the domain glossary
(Checkout-Registered, Automation Enabled, Reading Catalog Sync, Answer
Capture Contract) if cross-referencing is ever needed.
