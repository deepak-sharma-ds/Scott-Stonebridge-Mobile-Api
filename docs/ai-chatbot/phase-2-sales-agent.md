# Phase 2 — AI Sales Agent

## Overview

Phase 2 extends Phase 1 without rewriting any existing services. It adds six sub-phases:

| Sub-phase | Focus |
|---|---|
| A | Proactive trigger engine |
| B | Lead capture + abandon recovery |
| C | Upsell / cross-sell intelligence |
| D | Store knowledge sync |
| E | Conversion analytics |
| F | Multi-locale support |

**Core principle: extend only, never rewrite.**

---

## Phase A — Proactive Triggers

### Purpose

Surface contextual proactive messages at the right moment: exit intent, time-on-page, scroll depth, and cart abandonment.

### Key Component: `ProactiveTriggerService`

| Method | Signature | Description |
|---|---|---|
| `getTopTriggerForPage` | `getTopTriggerForPage(string $shopDomain, string $pageType, string $sessionHash): ?TriggerEvaluationDTO` | Queries `trigger_rules` ordered by priority, checks Redis fired-flag, returns the first unfired match or `null` |
| `shouldFire` | `shouldFire(TriggerRule $rule, array $context): bool` | Evaluates whether the rule's `trigger_value` thresholds are met by the current context |
| `markFired` | `markFired(TriggerRule $rule, string $sessionHash): void` | Sets Redis flag `ai:trigger:fired:{shop}:{page}:{hash}` with a 24-hour TTL |
| `buildProactiveMessage` | `buildProactiveMessage(TriggerRule $rule, array $context): string` | Interpolates `{product_name}`, `{cart_total}`, and `{shop_name}` tokens in the rule's message template |

### Model: `TriggerRule`

| Column | Type | Description |
|---|---|---|
| `shop_domain` | string | Shopify shop domain |
| `page_type` | enum | `home` / `product` / `cart` / `collection` / `all` |
| `trigger_type` | enum | `exit_intent` / `time_on_page` / `scroll_depth` / `cart_abandonment` |
| `trigger_value` | int | Threshold value (seconds for time-based, percentage for scroll/cart) |
| `message_template` | text | Template string with interpolation tokens |
| `is_active` | bool | Whether the rule is currently active |
| `priority` | int | Lower = higher priority |

### Endpoints

| Method | Path | Description |
|---|---|---|
| `GET` | `/api/v1/ai/triggers/{shop_domain}?page_type=cart&session_hash=xxx` | Returns `{has_trigger: bool, trigger: {...}}` |
| `POST` | `/api/v1/ai/triggers/event` | Body: `{event_type: trigger_opened\|trigger_dismissed, trigger_rule_id, session_id}` |

---

## Phase B — Lead Capture + Abandon Recovery

### Purpose

Capture a visitor's email during chat. If the session ends with cart items and no purchase, send a recovery email after a configurable delay.

### Key Component: `LeadCaptureService`

| Method | Signature | Description |
|---|---|---|
| `capture` | `capture(array $data): AiLead\|false` | Email-normalised upsert; returns `false` on duplicate |
| `isCaptured` | `isCaptured(string $sessionId): bool` | Returns whether a lead has been captured for the session |
| `updateStatus` | `updateStatus(AiLead $lead, string $status): void` | Updates lead status |

### Model: `AiLead`

| Column | Type | Description |
|---|---|---|
| `session_id` | string | Associated chat session |
| `shop_domain` | string | Shopify shop domain |
| `email` | string | Normalised email address |
| `name` | string\|null | Visitor name |
| `cart_snapshot_json` | json | Cart contents at time of capture |
| `source` | enum | `proactive_trigger` / `manual_input` / `escalation` |
| `status` | enum | `new` / `recovery_sent` / `converted` / `unsubscribed` |
| `recovery_sent_at` | datetime\|null | Timestamp when recovery email was sent |

### Abandon Recovery Flow

```
ChatbotService::endSession
        |
        v
LeadCaptureService::isCaptured?   AND   lead has cart items?   AND   status = 'new'?
        |
        v (all true)
SendAbandonRecoveryEmailJob dispatched with ->delay(now()->addMinutes(30))
        |
        v  (job fires)
Re-check status (idempotent gate — bail if status != 'new')
        |
        v
AbandonRecoveryMail sent
status = 'recovery_sent', recovery_sent_at = now()
        |
        v
StoreConversionEventJob dispatched with event_type = 'abandon_recovery_sent'
```

### Endpoint

| Method | Path | Rate Limit | Description |
|---|---|---|---|
| `POST` | `/api/v1/ai/leads/capture` | 5/min/session | Captures lead email and cart snapshot |

---

## Phase C — Upsell / Cross-Sell Intelligence

### Purpose

Return product recommendations and free-shipping gap based on cart contents.

### Key Component: `UpsellService`

| Method | Signature | Description |
|---|---|---|
| `getUpsells` | `getUpsells(array $cartItems, string $shopDomain, ?string $currency): array<UpsellSuggestionDTO>` | Calls Shopify `productRecommendations` per cart item, deduplicates against cart IDs, cached 10 min per product in Redis |
| `getCrossSells` | `getCrossSells(string $productId, string $shopDomain, ?string $currency): array<UpsellSuggestionDTO>` | Same recommendations API; excludes the source product from results |
| `getFreeShippingGap` | `getFreeShippingGap(float $cartTotal, string $shopDomain): ?float` | Reads `shop_settings.free_shipping_threshold`; falls back to `CHATBOT_DEFAULT_FREE_SHIP_THRESHOLD` |

### DTO: `UpsellSuggestionDTO`

Fields: `id`, `title`, `handle`, `price`, `compareAtPrice`, `imageSrc`, `available`, `tags`

### Intent Reclassification

Applied inside `IntentDetectionService` after initial classification:

| Condition | Reclassified Intent | Confidence |
|---|---|---|
| `cart_help` + `cart_total < free_shipping_threshold` | `upsell_opportunity` | 0.8 |
| `product_support` + cart has no collection overlap with viewed product | `cross_sell_opportunity` | 0.7 |

### Endpoint

| Method | Path | Description |
|---|---|---|
| `POST` | `/api/v1/ai/upsell/suggestions` | Returns `{upsells: [...], free_shipping_gap: float\|null}` |

---

## Phase D — Store Knowledge Sync

### Purpose

Sync Shopify pages, policies, and blog articles into the `store_knowledge` table as AI-summarised snippets. Inject relevant snippets into the system prompt.

### Key Component: `StoreKnowledgeService`

| Method | Signature | Description |
|---|---|---|
| `syncAll` | `syncAll(string $shopDomain): void` | Paginates Admin API (pages + articles + policies), dispatches `SummariseKnowledgeItemJob` per item |
| `getKnowledgeForPrompt` | `getKnowledgeForPrompt(string $shopDomain, array $intents): string` | Reads Redis index (24h TTL), maps intents to content types via `sales.knowledge.intent_content_map`, assembles a ≤500-token block |
| `upsertFaq` | `upsertFaq(string $shopDomain, string $question, string $answer): StoreKnowledge` | Direct upsert + immediate re-summarise |

### Jobs

**`SummariseKnowledgeItemJob`**
- Calls `gpt-4.1-mini` in JSON mode for a ≤300-token summary
- Fallback: truncates raw content to 300 tokens if OpenAI fails

**`SyncStoreKnowledgeJob`**

| Property | Value |
|---|---|
| Queue | `sync` |
| `$tries` | 3 |
| `$timeout` | 120 |
| `$backoff` | `[300, 600, 1200]` |

Dispatched on:
1. First-run during `startSession` when no rows exist for the shop domain
2. Daily at `KNOWLEDGE_SYNC_HOUR` (default `02:00`)

### Intent → Content Type Map

| Intent | Content Types |
|---|---|
| `refund_policy` | `policy` |
| `shipping_question` | `policy` |
| `product_support` | `page`, `blog` |
| `recommendation` | `blog`, `page` |
| `order_tracking` | `policy` |
| `cart_help` | `policy` |
| `upsell_opportunity` | `blog` |
| `cross_sell_opportunity` | `blog` |

### Endpoint

| Method | Path | Middleware | Description |
|---|---|---|---|
| `POST` | `/api/v1/ai/knowledge/faq` | `shopify.auth` (admin only) | Upserts a FAQ entry for the shop |

---

## Phase E — Conversion Analytics

### Purpose

Track funnel events from `chat_opened` through `order_placed`, attribute revenue to AI conversations, and calculate the abandonment recovery rate.

### Key Component: `StoreConversionEventJob`

Queue: `analytics`

1. Inserts a row into `conversion_events`
2. On `event_type = 'order_placed'`: updates `ai_conversations.revenue_attributed` and sets `conversion_type = 'direct'`
3. If the same session previously had an `abandon_recovery_sent` event: `conversion_type = 'assisted'`

### Model: `ConversionEvent`

Append-only — no `updated_at`.

| Column | Type | Description |
|---|---|---|
| `session_id` | string | Associated chat session |
| `shop_domain` | string | Shopify shop domain |
| `event_type` | string | See allowed event types below |
| `product_id` | string\|null | Associated product if applicable |
| `order_id` | string\|null | Associated order if applicable |
| `revenue` | decimal\|null | Revenue value for order events |
| `metadata_json` | json | Arbitrary event metadata |

### AiConversation Additions

| Column | Type | Description |
|---|---|---|
| `revenue_attributed` | decimal | Revenue attributed to this conversation |
| `conversion_type` | enum\|null | `direct` / `assisted` / `abandoned` |
| `lead_captured` | bool | Whether a lead was captured in this session |

### AnalyticsService Methods (Phase 2 additions)

| Method | Description |
|---|---|
| `getConversionRate` | Conversations with a purchase / total conversations |
| `getRevenueAttributed` | Total attributed revenue for a shop and date range |
| `getLeadCaptureRate` | Sessions with a lead / total sessions |
| `getTopConvertingIntents` | Intents ranked by downstream conversion |
| `getAbandonRecoveryRate` | Recovery emails sent that led to a purchase |

### Allowed Event Types

`chat_opened`, `message_sent`, `product_clicked`, `upsell_clicked`, `upsell_added_to_cart`, `lead_captured`, `checkout_started`, `order_placed`, `abandon_recovery_sent`, `trigger_fired`, `trigger_opened`, `trigger_dismissed`, `escalation_triggered`, `chat_closed`

### Endpoint

| Method | Path | Rate Limit | Description |
|---|---|---|---|
| `POST` | `/api/v1/ai/analytics/event` | 120/min/session | Records a conversion funnel event |

---

## Phase F — Multi-Locale Support

### Purpose

Resolve chat locale from multiple sources, seed localised welcome messages, cache locale per session, and inject a locale rule into the system prompt.

### Locale Resolution Priority

Resolution falls through each source in order until a valid, allowed locale is found:

| Priority | Source | Notes |
|---|---|---|
| 1 | `shopify_locale` payload field | From `window.Shopify.locale` on the frontend |
| 2 | `locale` payload field | Legacy frontend field |
| 3 | `Accept-Language` request header | First valid IETF tag; region subtag stripped (`en-US` → `en`) |
| 4 | `shop_settings.default_locale_override` | Per-shop fallback |
| 5 | `config('sales.locale.fallback', 'en')` | Application-level fallback |

**Allow-list clamping:** If `shop_settings.allowed_locales_json` is set, the resolved locale must be in that list. If a candidate is not in the list, resolution falls through to the next priority. If all candidates fail, prefer `default_locale_override` (if it is in the list), otherwise use `fallback`.

### Key Component: `ShopSetting` Model

| Column | Type | Description |
|---|---|---|
| `shop_domain` | string | Shopify shop domain |
| `default_locale_override` | string\|null | Per-shop default locale |
| `allowed_locales_json` | json\|null | Array of permitted locale codes |
| `welcome_messages_json` | json\|null | Keyed by locale code, e.g. `{"en": "Hello!", "fr": "Bonjour!"}` |
| `free_shipping_threshold` | decimal\|null | Free-shipping threshold for upsell gap calculation |

| Method | Signature | Description |
|---|---|---|
| `welcomeFor` | `welcomeFor(string $locale): ?string` | Returns the welcome message for the given locale, or `null` if not set |
| `locallyAllowed` | `locallyAllowed(string $locale): bool` | Returns `true` if the locale is in the allow-list, or if no allow-list is configured |

### Welcome Message Seeding

After the locale is resolved:
1. Check `shop_settings.welcome_messages_json[$locale]`
2. If a message exists, create an `AiMessage` with `role = assistant` and `metadata = ['source' => 'welcome', 'locale' => $locale]`

### Cache

Redis key: `ai:locale:{session_id}` — TTL: **7200 seconds (2 hours)**
