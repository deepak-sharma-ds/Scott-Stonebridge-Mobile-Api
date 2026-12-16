# Campaign Responses may be admin hand-authored, not only OpenAI-generated

**Context**: ADR 0003 established Campaign Responses as OpenAI-generated content, produced once per (campaign, product) ahead of send time. Client feedback found the generic AI copy unsatisfying for some pairings, and wants direct control over what a buyer sees.

**Decision**: `campaign_product_responses` gains a `source` enum (`ai`|`manual`). Admin picks per Campaign Product, defaulting to `manual`. Manual mode skips the OpenAI call entirely — admin pastes the body directly. AI-specific columns (`model_used`, `prompt_tokens`, `completion_tokens`, `generated_at`) are nulled when `source=manual`, since they describe a generation event that didn't happen. The one-per-pairing, generated-before-send constraint from ADR 0003 is unchanged — it governs *when* content is finalized, not *how* it's produced.

**Why**: Removes forced reliance on AI copy quality without touching the fail-safe pregeneration contract order processing depends on.
