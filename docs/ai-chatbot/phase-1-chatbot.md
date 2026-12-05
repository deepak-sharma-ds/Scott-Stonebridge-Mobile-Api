# Phase 1 — Core AI Chatbot

## Overview

Phase 1 delivers the base AI chatbot: session lifecycle, intent detection, context resolution, OpenAI prompt completion, SSE streaming, safety filtering, escalation, and analytics.

---

## Key Services

### ChatbotService

**File:** `app/Services/AI/ChatbotService.php`

Orchestrator for all chatbot operations. Coordinates the full request/response pipeline across safety, intent, context, prompt, and AI response services.

| Method | Signature | Description |
|---|---|---|
| `startSession` | `startSession(array $payload): AiConversation` | Validates payload, creates `AiConversation` record, fires `session_started` analytics event |
| `handleMessage` | `handleMessage(ChatRequestDTO): AIResponseDTO` | Runs safety checks → intent detection → context resolution → prompt build → AI completion → stores messages → fires analytics |
| `endSession` | `endSession(string $sessionId): AiConversation` | Marks conversation `ended`, queues `GenerateConversationSummaryJob`, fires `session_ended` analytics event |

---

### SafetyService

Sanitises user input, asserts content is safe, and enforces rate limits.

| Method | Description |
|---|---|
| `sanitize(string $input): string` | Strips disallowed HTML, normalises whitespace, truncates to max length |
| `assertSafe(string $input): void` | Throws `UnsafeContentException` if input contains blocked patterns |
| `assertWithinLimits(string $sessionId, string $ip): void` | Enforces per-session and per-IP message rate limits; throws `RateLimitExceededException` on breach |

---

### IntentDetectionService

Hybrid classifier: keyword regex fast path (no LLM cost) + OpenAI JSON classifier fallback. Returns an `IntentDTO` with `name` and `confidence` (0–1).

| Method | Signature | Description |
|---|---|---|
| `detect` | `detect(string $message, array $context): IntentDTO` | Runs keyword matching first; if no confident match, calls OpenAI JSON classifier and returns the result |

---

### ShopifyContextService

Resolves Shopify context (product, cart, order) from the `$context` array. Calls `StorefrontApiClient` / `AdminApiClient` via their interfaces.

| Method | Description |
|---|---|
| `resolve(array $context): ShopifyContextDTO` | Resolves product, cart, and order data from the provided context array |

---

### ProductRecommendationService

Searches store products for recommendation-intent messages.

| Method | Description |
|---|---|
| `search(string $query, string $shopDomain): array` | Returns an array of matching products for the given query |

---

### PromptBuilderService

Assembles the `messages` array for OpenAI using the Blade template `resources/views/ai/prompts/system.blade.php`.

| Method | Description |
|---|---|
| `build(array $context, IntentDTO $intent, array $history): array` | Returns the fully assembled messages array ready for OpenAI |

---

### AIResponseService

Calls OpenAI `/chat/completions` and returns a typed response DTO.

| Method | Description |
|---|---|
| `complete(array $messages, string $model): AIResponseDTO` | Sends the messages payload to OpenAI and returns `AIResponseDTO` with `content`, `intent`, `products`, `usage`, `latencyMs`, `model` |

---

### StreamingService

SSE streaming via Symfony `StreamedResponse`.

| Method | Description |
|---|---|
| `stream(callable $generator): StreamedResponse` | Wraps the generator in an SSE-formatted `StreamedResponse` with correct headers |

---

### ConversationService

Manages `AiConversation` and `AiMessage` records.

| Method | Description |
|---|---|
| `start(array $payload): AiConversation` | Creates and returns a new `AiConversation` |
| `findBySession(string $sessionId): AiConversation` | Finds a conversation by session ID; throws `ModelNotFoundException` if not found |
| `recordUserMessage(AiConversation, string $content, array $metadata): AiMessage` | Persists a user-role message |
| `recordAssistantMessage(AiConversation, string $content, array $metadata): AiMessage` | Persists an assistant-role message |
| `end(AiConversation): AiConversation` | Sets status to `ended` and records `ended_at` |
| `history(AiConversation, int $limit): Collection` | Returns recent messages ordered oldest-first |

---

### EscalationService

Triggers a human support handoff and dispatches `NotifyEscalationJob`.

| Method | Description |
|---|---|
| `trigger(AiConversation, string $reason): void` | Sets status to `escalated`, records reason, dispatches `NotifyEscalationJob` |

---

### AnalyticsService

Dispatches `StoreAnalyticsJob` which writes events to the `ai` log channel. Phase 2 extends this with conversion metrics.

**Events fired:**

| Event | Trigger |
|---|---|
| `session_started` | `ChatbotService::startSession` |
| `message_sent` | User message recorded |
| `message_received` | Assistant message recorded |
| `recommendation_served` | Products included in response |
| `session_ended` | `ChatbotService::endSession` |

---

## Intent System

The intent system uses a hybrid keyword-regex fast path followed by an OpenAI JSON classifier fallback. The confidence threshold is controlled by `CHATBOT_INTENT_CONFIDENCE_THRESHOLD` (default `0.65`). Any result below the threshold falls back to `unknown`.

| Intent | Description | Typical Trigger Phrases |
|---|---|---|
| `product_support` | Product-related questions | "tell me about", "what does X do", "how does X work" |
| `recommendation` | Product suggestions | "suggest", "recommend", "looking for" |
| `order_tracking` | Order status enquiries | "where is my order", "track", "shipping status" |
| `refund_policy` | Refund and return questions | "refund", "return", "money back" |
| `shipping_question` | Shipping cost and delivery time | "shipping cost", "delivery time", "how long" |
| `cart_help` | Cart and checkout assistance | "cart", "checkout", "add to cart" |
| `greeting` | Conversation opening | "hi", "hello", "hey" |
| `upsell_opportunity` | *(Phase 2)* Auto-reclassified from `cart_help` when cart total is below the free-shipping threshold | — |
| `cross_sell_opportunity` | *(Phase 2)* Auto-reclassified from `product_support` when cart has no collection overlap with the viewed product | — |
| `unknown` | Fallback for unrecognised or low-confidence input | — |

---

## Conversation Lifecycle

Conversations progress through the following states:

```
active → ended
       → escalated
```

| Endpoint | Effect |
|---|---|
| `POST /chat/start` | Creates conversation; `status: active` |
| `POST /chat/message` | Appends user + assistant messages |
| `POST /chat/end` | Sets `status: ended`; queues `GenerateConversationSummaryJob` |
| `POST /chat/escalate` | Sets `status: escalated`; dispatches `NotifyEscalationJob` |

```
POST /chat/start
        |
        v
   status: active
        |
   POST /chat/message  (repeats)
        |
        +---> POST /chat/escalate --> status: escalated
        |                                    |
        v                                    v
   POST /chat/end                   NotifyEscalationJob dispatched
        |
        v
   status: ended
        |
        v
GenerateConversationSummaryJob queued
```

---

## Models

### AiConversation

- Has many `AiMessage`
- Has many `AiLead` *(Phase 2)*
- Session-based; no User relationship
- Casts: `metadata` → `array`, all timestamps → `datetime`

### AiMessage

- Belongs to `AiConversation`
- `role`: `user` | `assistant` | `system`
- Casts: `metadata` → `array`, all timestamps → `datetime`

---

## Background Jobs (Phase 1)

| Job | Queue | Trigger | Description |
|---|---|---|---|
| `GenerateConversationSummaryJob` | `ai` | Session end | Calls OpenAI to summarise the full conversation; stores result in `ai_conversations.summary` |
| `StoreAnalyticsJob` | `ai` | Various analytics events | Writes analytics event data to the `ai` log channel |
| `NotifyEscalationJob` | `ai` | Escalation triggered | Emails the escalation recipient and optionally sends a Slack webhook notification |
