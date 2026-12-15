# AI Chatbot & Sales Agent — System Architecture

---

## Overview

The system is built in two phases that share a common service layer.

**Phase 1 — Core Chatbot**

- Session management: create/resume conversations keyed by `session_id` and `shop_domain`.
- Intent detection: hybrid pipeline — fast regex patterns first, OpenAI fallback for ambiguous inputs, result cached in Redis.
- Prompt assembly: Blade template (`resources/views/ai/prompts/system.blade.php`) rendered by `PromptBuilderService` with dynamic knowledge and upsell blocks.
- OpenAI completion: standard chat/completions call via `AIResponseService`.
- SSE streaming: `StreamController` → `StreamingService` using Symfony `StreamedResponse`.
- Escalation: detected when confidence is low or the user requests human support; triggers `NotifyEscalationJob`.
- Analytics: every interaction recorded via `AnalyticsService` → `StoreAnalyticsJob`.

**Phase 2 — Sales Agent**

- Phase A — Proactive triggers: rule-based welcome and nudge messages based on page type and session context.
- Phase B — Lead capture and abandon recovery: capture email/name mid-conversation; `SendAbandonRecoveryEmailJob` dispatched on exit.
- Phase C — Upsell/cross-sell engine: product recommendations injected into the system prompt based on cart intent.
- Phase D — Store knowledge sync: Shopify pages, blogs, and policies pulled via Admin GraphQL, summarised by GPT-4.1, stored in `store_knowledge`.
- Phase E — Conversion analytics: append-only `conversion_events` table with revenue attribution per session.
- Phase F — Multi-locale support: five-step locale resolution per session, cached per session in Redis.

---

## Directory Structure

```
app/
  Contracts/Services/AI/         # Phase 1 service interfaces
  Contracts/Services/Sales/      # Phase 2 service interfaces
  Services/AI/                   # Phase 1 service implementations
  Services/Sales/                # Phase 2 service implementations
  Http/Controllers/Api/V1/AI/    # Chat + Stream controllers
  Http/Controllers/Api/V1/Sales/ # Trigger, Lead, Upsell, Knowledge, ConversionEvent controllers
  Models/                        # AiConversation, AiMessage, AiLead, TriggerRule,
                                 #   StoreKnowledge, ConversionEvent, ShopSetting
  Jobs/AI/                       # GenerateConversationSummaryJob, StoreAnalyticsJob,
                                 #   NotifyEscalationJob
  Jobs/Sales/                    # SendAbandonRecoveryEmailJob, SyncStoreKnowledgeJob,
                                 #   SummariseKnowledgeItemJob, StoreConversionEventJob
  DTOs/Chat/                     # ChatRequestDTO, AIResponseDTO, IntentDTO
  DTOs/Sales/                    # TriggerEvaluationDTO, LeadCaptureDTO,
                                 #   UpsellSuggestionDTO, KnowledgeSnippetDTO
  GraphQL/                       # storefront/ and admin/ .graphql query files
resources/views/ai/prompts/      # system.blade.php — system prompt template
config/
  chatbot.php                    # Phase 1 tunables (model, token budget, TTLs, etc.)
  sales.php                      # Phase 2 tunables (trigger rules, recovery timing, etc.)
```

---

## Service Map — Phase 1

### Chat request flow

```
ChatController
  └── ChatbotService (orchestrator)
        ├── SafetyService               — content moderation / block list check
        ├── IntentDetectionService      — regex fast path + OpenAI fallback
        ├── ShopifyContextService       — cart + product context via Storefront GraphQL
        ├── ProductRecommendationService — related product suggestions
        ├── PromptBuilderService        — assemble system prompt via Blade template
        ├── AIResponseService           — OpenAI chat/completions call
        ├── ConversationService         — persist messages, manage conversation state
        └── AnalyticsService            — dispatch StoreAnalyticsJob
```

### Streaming flow

```
StreamController
  └── StreamingService
        └── Symfony StreamedResponse (SSE, text/event-stream)
```

---

## Service Map — Phase 2

`ChatbotService::startSession` is extended with:

1. **Locale resolution** — five-step priority (see Request Lifecycle section).
2. **Welcome message seeding** — `ProactiveTriggerService` evaluates `trigger_rules` on session start.
3. **First-run knowledge sync** — `StoreKnowledgeService::maybeQueueFirstRunKnowledgeSync` dispatches `SyncStoreKnowledgeJob` if the shop has no knowledge rows yet.
4. **Abandon recovery dispatch** — `LeadCaptureService` hooks into session close/timeout to dispatch `SendAbandonRecoveryEmailJob` when an email has been captured.

New services and their responsibilities:

| Service | Responsibility |
|---|---|
| `ProactiveTriggerService` | Evaluate `trigger_rules`, enforce per-session fire limits via Redis, return message template |
| `LeadCaptureService` | Create/update `ai_leads`, gate abandon-recovery dispatch |
| `UpsellService` | Build upsell suggestion list from cart contents + Storefront GraphQL, cache result |
| `StoreKnowledgeService` | Query `store_knowledge`, assemble knowledge index, trigger background sync |

New job queues used by Phase 2:

| Queue | Job(s) |
|---|---|
| `recovery` | `SendAbandonRecoveryEmailJob` |
| `sync` | `SyncStoreKnowledgeJob`, `SummariseKnowledgeItemJob` |
| `analytics` | `StoreConversionEventJob` |

---

## Database Schema

### `ai_conversations`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint unsigned | Primary key |
| `session_id` | varchar | Unique per mobile session |
| `shop_domain` | varchar | Shopify shop domain |
| `locale` | varchar | Resolved locale (e.g. `en`, `fr`) |
| `status` | varchar | `active`, `escalated`, `closed` |
| `revenue_attributed` | decimal | Sum of revenue from conversion events |
| `conversion_type` | varchar | Last conversion type recorded |
| `lead_captured` | boolean | Whether an `ai_leads` row exists for this session |

### `ai_messages`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint unsigned | Primary key |
| `conversation_id` | bigint unsigned | FK → `ai_conversations` |
| `role` | varchar | `user`, `assistant`, `system` |
| `message` | text | Message content |
| `metadata_json` | json | Intent, tokens used, latency, etc. |

### `ai_leads`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint unsigned | Primary key |
| `session_id` | varchar | Corresponds to `ai_conversations.session_id` |
| `shop_domain` | varchar | Shopify shop domain |
| `email` | varchar | Captured email address |
| `name` | varchar | Captured name (nullable) |
| `cart_snapshot_json` | json | Cart line items at time of capture |
| `source` | varchar | How lead was captured (`chatbot`, `trigger`, etc.) |
| `status` | varchar | `new`, `recovery_sent`, `converted` |

### `trigger_rules`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint unsigned | Primary key |
| `shop_domain` | varchar | Shopify shop domain |
| `page_type` | varchar | `product`, `cart`, `checkout`, `home`, etc. |
| `trigger_type` | varchar | `time_on_page`, `scroll_depth`, `exit_intent`, etc. |
| `trigger_value` | varchar | Threshold value for the trigger |
| `message_template` | text | Handlebars-style template with `{{product_title}}` etc. |
| `is_active` | boolean | Whether this rule is currently enabled |
| `priority` | integer | Lower number = higher priority; rules evaluated in order |

### `store_knowledge`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint unsigned | Primary key |
| `shop_domain` | varchar | Shopify shop domain |
| `content_type` | varchar | `policy`, `blog`, `page`, `faq` |
| `title` | varchar | Content title |
| `summary` | text | GPT-4.1-summarised content, injected into system prompt |
| `last_synced_at` | timestamp | When this row was last refreshed from Shopify |

### `conversion_events`

Append-only. Rows are never updated, only inserted.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint unsigned | Primary key |
| `session_id` | varchar | Corresponds to `ai_conversations.session_id` |
| `event_type` | varchar | `add_to_cart`, `checkout_started`, `order_placed`, etc. |
| `product_id` | varchar | Shopify product GID (nullable) |
| `order_id` | varchar | Shopify order GID (nullable) |
| `revenue` | decimal | Revenue value for this event (nullable) |
| `metadata_json` | json | Arbitrary event context |

### `shop_settings`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint unsigned | Primary key |
| `shop_domain` | varchar | Unique per shop |
| `default_locale_override` | varchar | Admin-configured locale override (nullable) |
| `allowed_locales_json` | json | Array of permitted locale codes |
| `welcome_messages_json` | json | Locale-keyed welcome message map |
| `free_shipping_threshold` | decimal | Used in upsell prompt copy (nullable) |

---

## Cache Architecture

All cache keys use the `Redis` store. TTLs are defined in `config/chatbot.php` and `config/sales.php`.

| Key Pattern | Description | TTL |
|---|---|---|
| `ai:locale:{session_id}` | Resolved locale for a session | 7200 s |
| `ai:upsell:{shop}:{country}:{md5(productId)}` | Product recommendation results | 600 s |
| `ai:knowledge:{shop}` | Assembled knowledge index for a shop | 86400 s |
| `ai:trigger:fired:{shop}:{pageType}:{sessionHash}` | Flag preventing a trigger from firing twice | 86400 s |
| `intent:{hash}` | Intent detection result keyed by input hash | 300 s |
| `shopify:storefront:*` | Shopify Storefront GraphQL response cache | varies |

---

## Queue Architecture

Five named queues. Each queue's `retry_after` exceeds its longest expected job `timeout`.

| Queue | Purpose | Key Jobs |
|---|---|---|
| `ai` | Core chatbot async work | `GenerateConversationSummaryJob`, `StoreAnalyticsJob`, `NotifyEscalationJob` |
| `sales` | Phase 2 placeholder / future sales jobs | — |
| `recovery` | Abandon-recovery emails | `SendAbandonRecoveryEmailJob` |
| `sync` | Shopify knowledge sync and summarisation | `SyncStoreKnowledgeJob`, `SummariseKnowledgeItemJob` |
| `analytics` | Conversion event persistence | `StoreConversionEventJob` |

---

## Request Lifecycle — `startSession`

1. `StartSessionRequest` validates `session_id`, `shop_domain`, `page_type`, `locale` (optional), and `cart` (optional).
2. `ChatController::start` receives the validated request and delegates to `ChatbotService::startSession`.
3. `ChatbotService::startSession` calls `resolveShopSetting` — fetches (or creates) the `shop_settings` row for this `shop_domain`.
4. `resolveLocale` applies the five-step priority chain:
   - (1) `shop_settings.default_locale_override` if set
   - (2) Locale from the incoming request payload
   - (3) Locale header (`Accept-Language`)
   - (4) Shop's Shopify-configured primary locale (from Storefront API)
   - (5) Hardcoded fallback `en`
5. `ConversationService::start` creates or resumes the `ai_conversations` row.
6. `cacheSessionLocale` writes the resolved locale to `ai:locale:{session_id}` in Redis (TTL 7200 s).
7. `maybeSeedWelcomeMessage` calls `ProactiveTriggerService` to evaluate `trigger_rules` for this `page_type`; if a rule fires an initial assistant message is inserted via `ConversationService`.
8. `AnalyticsService::record` dispatches `StoreAnalyticsJob` on the `analytics` queue.
9. `maybeQueueFirstRunKnowledgeSync` checks whether any `store_knowledge` rows exist for this `shop_domain`; if not, dispatches `SyncStoreKnowledgeJob` on the `sync` queue.
10. Returns `ConversationResource` with HTTP 201.

---

## Token Budget

The system prompt is guarded against token overrun. The hard limit is **800 tokens** for the assembled system prompt. `PromptBuilderService` constructs the prompt in blocks:

| Block | Condition | Approximate size |
|---|---|---|
| Base system prompt | Always | ~300 tokens |
| Upsell block | Intent is `upsell`, `cross_sell`, or `cart` | ~150 tokens |
| Knowledge block | Always (capped at 500 tokens) | ≤ 500 tokens |
| Locale rule block | Always | ~50 tokens |

If the assembled prompt exceeds 800 tokens, `PromptBuilderService` logs a warning to the `ai` log channel and truncates the knowledge block to fit within budget. The upsell and locale blocks are never truncated as they are essential to sales and localisation behaviour.
