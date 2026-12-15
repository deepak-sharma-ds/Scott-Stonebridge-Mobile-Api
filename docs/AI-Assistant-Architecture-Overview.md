# AI Assistant — End-to-End Architecture & Implementation Overview

> Audience: Tech Lead & Client.
> Scope: Backend + Shopify integration for the Scott Stonebridge AI chatbot (Laravel 11, PHP 8.5).
> Stack: Laravel 11 · OpenAI Streaming · Shopify Storefront MCP · Shopify Customer Account MCP + GraphQL · MySQL · Redis · SSE.

---

## 1. Executive Summary

The AI Assistant is a production grade conversational commerce layer embedded into the Shopify storefront. It answers questions about the brand, recommends products, manages the cart in real time, tracks orders, captures leads, and surfaces upsell offers — all through a single chat widget streamed over Server-Sent Events.

The backend is a stateless Laravel API that orchestrates: safety + intent detection, dynamic prompt assembly, tool-driven OpenAI streaming, Shopify MCP calls (Storefront + Customer Account), OAuth (PKCE) for authenticated order lookups, and a vector-ranked store knowledge base. Persistence covers conversations, messages, leads, customer sessions, and synced knowledge.

**Key numbers** (current state)
- 1 streaming endpoint, 5 chat REST endpoints, 8 sales/admin endpoints, 3 OAuth endpoints.
- 12 OpenAI tools (Storefront MCP, Customer MCP, GraphQL fallback, internal knowledge search).
- 8 SSE chunk types (`text`, `products`, `order_tracking`, `cart`, `auth_required`, `error`, `done`, `[DONE]`).
- Up to 4 tool-loop iterations per turn — bounded latency.
- Knowledge base: ~260 rows/shop, hybrid FULLTEXT + cosine ranking.
- Self-heal on stale session id → zero "Conversation not found" UX failures after backend URL swap.

---

## 2. System Context — Where the Backend Sits

```mermaid
flowchart LR
    subgraph Customer["Customer Browser"]
        WIDGET[Chat Widget<br/>Shopify Theme JS]
    end

    subgraph Backend["Laravel 11 API · scottmobileapp.24livehost.com"]
        ROUTES[/api/v1/ai/*/]
        SVC[AI Service Layer]
        DB[(MySQL)]
        REDIS[(Redis<br/>cache + queue)]
    end

    subgraph Shopify["Shopify"]
        STOREFRONT[Storefront MCP]
        CUSTOMER[Customer Account<br/>MCP + GraphQL]
        ADMIN[Admin GraphQL]
        OAUTH[OAuth · PKCE]
    end

    subgraph OpenAI["OpenAI"]
        CHAT[Chat Completions<br/>streaming + tools]
        EMBED[Embeddings<br/>text-embedding-3-small]
    end

    WIDGET -- SSE --> ROUTES
    ROUTES --> SVC
    SVC --> DB
    SVC --> REDIS
    SVC <-->|tool calls| CHAT
    SVC --> EMBED
    SVC --> STOREFRONT
    SVC --> CUSTOMER
    SVC --> ADMIN
    WIDGET -- popup --> OAUTH
    OAUTH --> ROUTES
```

---

## 3. High-Level Module Layout

```mermaid
flowchart TB
    HTTP[HTTP Layer<br/>Controllers + FormRequests]
    SVC[Service Layer<br/>Orchestration + Business Rules]
    INT[Integration Layer<br/>MCP + GraphQL + OpenAI]
    DATA[Data Layer<br/>Eloquent Models + Migrations]
    JOBS[Async Jobs<br/>Redis Queue]

    HTTP --> SVC
    SVC --> INT
    SVC --> DATA
    SVC --> JOBS
    JOBS --> DATA
    JOBS --> INT
```

| Layer | Folder | Responsibility |
|---|---|---|
| HTTP | `app/Http/Controllers/Api/V1/AI/*`, `Sales/*` | Validate input, delegate to services, format response envelope. Thin. |
| Service | `app/Services/AI/*`, `app/Services/Sales/*` | All business logic. Orchestration. Single source of truth for behavior. |
| Integration | `app/Services/AI/MCP/*`, `app/Services/Shopify/*` | Network adapters. MCP JSON-RPC, GraphQL, OpenAI clients. |
| Data | `app/Models/Ai*`, `Store*` + migrations | Eloquent models. No business logic. |
| Async | `app/Jobs/AI/*`, `app/Jobs/Sales/*` | Heavy work off the request thread (summaries, knowledge sync, recovery email). |

---

## 4. HTTP Surface (Routes Inventory)

All under `/api/v1/ai/`. Public by default. Rate-limited per group.

### Chat
| Verb | Path | Action | Throttle |
|---|---|---|---|
| POST | `/chat/start` | Bootstrap session, return session_id + widget config | `ai-chat-message` |
| POST | `/chat/message` | Non-streamed reply (fallback) | `ai-chat-message` |
| POST | `/chat/stream/{session}` | **SSE streaming reply (primary)** | `ai-chat-stream` |
| GET | `/chat/history/{session}` | Paginated transcript | — |
| POST | `/chat/end` | Close session, queue summary | `ai-chat-message` |
| POST | `/chat/escalate` | Trigger human handoff | `ai-chat-message` |

### Sales (Phases A–E)
| Verb | Path | Purpose |
|---|---|---|
| GET | `/triggers/{shop_domain}` | Top active proactive popup for the page |
| POST | `/triggers/event` | Record popup open/dismiss |
| POST | `/leads/capture` | Capture email + cart snapshot |
| POST | `/upsell/suggestions` | Complementary products + free-ship gap |
| POST | `/knowledge/faq` | Merchant FAQ upsert (auth required) |
| POST | `/analytics/event` | Funnel event ingestion |

### OAuth (Customer Account)
| Verb | Path | Purpose |
|---|---|---|
| GET | `/oauth/customer/start` | PKCE init → redirect to Shopify |
| GET | `/oauth/customer/callback` | Token exchange → persist → close popup |
| GET | `/oauth/customer/status` | Widget polls for authenticated state |

---

## 5. Per-Turn Request Lifecycle (Streaming)

The streamed reply is the **hot path**. Every other endpoint feeds or supports it.

```mermaid
sequenceDiagram
    autonumber
    participant W as Widget
    participant API as Laravel API
    participant DB as MySQL
    participant SAF as SafetyService
    participant INT as IntentDetectionService
    participant PB as PromptBuilderService
    participant KB as StoreKnowledge
    participant OAI as OpenAI Streaming
    participant TX as ToolExecutor
    participant SF as Storefront MCP
    participant CM as Customer MCP / GraphQL

    W->>API: POST /chat/start (shop, page, locale)
    API->>DB: insert ai_conversations
    API-->>W: { session_id, widget }

    W->>API: POST /chat/stream/{session} (message, context)
    API->>DB: findBySession (self-heal if missing)
    API->>SAF: sanitize + assertSafe + rate limit
    API->>INT: detect intent (keyword fast / LLM fallback)
    API->>KB: getKnowledgeForPrompt (FULLTEXT + cosine)
    API->>PB: build messages[]
    API->>OAI: stream(messages, tools[])
    loop tool loop · max 4
        OAI-->>API: text deltas → emit "text" chunks to widget
        OAI-->>API: finish_reason = tool_calls
        API->>TX: execute(tool, args, ctx)
        alt Storefront tool
            TX->>SF: JSON-RPC tools/call
            SF-->>TX: result
        else Customer tool
            TX->>CM: MCP call → on 401 → GraphQL fallback
            CM-->>TX: result OR auth_required
        end
        TX-->>API: ToolResult + chunk (products/cart/order_tracking)
        API-->>W: SSE chunk
        API->>OAI: stream(messages + tool result)
    end
    API-->>W: SSE "done"
    API->>DB: insert ai_messages (assistant)
```

---

## 6. Tool Loop Internals

The OpenAI streaming tool loop is the engine. It runs at most `MAX_TOOL_LOOPS = 4` iterations per user turn — a hard ceiling guards against runaway costs.

```mermaid
flowchart TD
    A[Start stream loop · loop = 0] --> B[OpenAI createStreamed<br/>messages + tools array]
    B --> C{Stream<br/>chunks}
    C -->|content delta| D[Emit type=text<br/>to widget SSE]
    C -->|tool_call delta| E[Merge by index<br/>accumulate id/name/args]
    C -->|finish_reason| F{Reason?}
    F -->|stop / length| G[Persist + emit type=done]
    F -->|tool_calls| H[Execute each tool<br/>via ToolExecutor]
    H --> I[Emit tool chunk<br/>products / cart / order_tracking]
    H --> J[Append role=tool messages]
    J --> K{loop < 4 ?}
    K -->|yes| B
    K -->|no| G
    G --> Z[End]
```

### Tool Inventory (12 tools)

| Tool | Source | Returns chunk |
|---|---|---|
| `search_shop_catalog` | Storefront MCP | `products` |
| `get_product_details` | Storefront GraphQL (MCP fallback) | `products` |
| `get_cart` | Storefront MCP | `cart` |
| `update_cart` | Storefront MCP | `cart` |
| `search_shop_policies_and_faqs` | Storefront MCP | `text` |
| `get_order_status` | Customer MCP → GraphQL fallback | `order_tracking` |
| `get_most_recent_order_status` | Customer MCP → GraphQL fallback | `order_tracking` |
| `search_knowledge_base` | Internal (DB hybrid search) | `text` |
| `capture_lead` | Internal (LeadCaptureService) | `text` |
| `get_upsell_suggestions` | Internal (UpsellService) | `products` |
| `request_authentication` | Internal (signal) | `auth_required` |
| `escalate_to_human` | Internal (EscalationService) | `text` |

---

## 7. SSE Chunk Catalogue

The widget consumes these chunk types. Backend contract is stable — frontend can rely on shape.

| Chunk `type` | Payload | When emitted |
|---|---|---|
| `text` | `{ content }` | Each OpenAI text delta — typed reply |
| `products` | `{ products: [{ id, title, image, price, variant_id, … }] }` | After `search_shop_catalog` / `get_product_details` / upsell |
| `cart` | `{ cart: { id, items[], subtotal, currency } }` | After `get_cart` / `update_cart` |
| `order_tracking` | `{ order_number, status, tracking_number, tracking_url, carrier, estimated_delivery }` | After order tools |
| `auth_required` | `{ reason, oauth_url }` | When Customer MCP returns 401 + no fallback |
| `error` | `{ message, code }` | Unrecoverable stream / provider failure |
| `done` | `{ done: true }` | Normal end-of-turn |
| `[DONE]` | (comment) | SSE end marker for the client EventSource adapter |

---

## 8. MCP Integration Layer

Two distinct Shopify MCP surfaces. One unauthenticated (catalog), one authenticated (orders).

```mermaid
flowchart LR
    TX[ToolExecutor]
    MCP[McpClient<br/>JSON-RPC 2.0 transport]
    SMCP[StorefrontMcpClient]
    CMCP[CustomerMcpClient]
    CGQL[CustomerAccountGraphClient]
    DISC[.well-known/<br/>customer-account-api<br/>1h cache]

    TX --> SMCP
    TX --> CMCP
    SMCP --> MCP
    CMCP --> MCP
    CMCP -.discover.-> DISC
    SMCP -.discover.-> DISC

    CMCP -. on 401 .-> CGQL
    CGQL -.discover graphql_api.-> DISC

    MCP --> SHOP[(Shopify MCP endpoint)]
    CGQL --> GQL[(Shopify Customer GraphQL)]
```

**Critical conventions** (battle-tested in production)
- Customer Account API requires **raw** access token in `Authorization`, no `Bearer ` prefix. Defensive strip in both clients.
- OAuth scope must be exactly `openid email customer-account-api:full`. The phantom `customer-account-mcp-api:full` is rejected by Shopify.
- Customer Account `Order.fulfillments` is a **Connection**, not a flat list — GraphQL query uses `fulfillments(first: 5) { edges { node { … } } }`.
- Endpoint discovery via `.well-known/customer-account-api`, cached 1h per shop.

---

## 9. OAuth (PKCE) — Authenticated Order Lookups

Used when the user asks about their order history. The widget opens a popup, completes Shopify auth, and the backend persists the token tied to the session id.

```mermaid
sequenceDiagram
    autonumber
    participant W as Widget
    participant POP as OAuth Popup
    participant API as Laravel API
    participant DB as MySQL
    participant SHO as Shopify OAuth

    W->>API: GET /oauth/customer/start?session_id=…
    API->>API: PKCE: gen verifier + challenge S256<br/>gen state (16B)
    API->>DB/Redis: cache state → { verifier, session_id }, TTL 600s
    API-->>POP: 302 to Shopify authorize (challenge, state)
    POP->>SHO: user logs in / consents
    SHO-->>POP: 302 /oauth/customer/callback?code&state
    POP->>API: GET /callback
    API->>DB/Redis: Cache::get state (prefetch-safe)
    API->>SHO: POST token (code + verifier)
    SHO-->>API: { access_token, refresh_token, expires_in }
    API->>DB: upsert ai_customer_sessions
    API-->>POP: HTML page → postMessage(scs_oauth_done) → close

    W->>API: GET /oauth/customer/status?session_id=…
    API-->>W: { authenticated, expires_at, refreshable }
```

**Persistence:** `ai_customer_sessions` (PK `session_id`): `customer_access_token`, `refresh_token`, `expires_at`, `refresh_token_expires_at`.

**Fallback hierarchy** when calling Customer tools:
1. MCP with valid token → success.
2. MCP rejects with 401 → Customer Account GraphQL with same scope.
3. GraphQL rejects with 401 → emit `auth_required` chunk → widget opens OAuth popup.

---

## 10. Knowledge Retrieval Pipeline

Knowledge = pages, blog posts, policies, FAQs, products, URLs. Synced from Shopify, summarised with GPT-4.1-mini, embedded for semantic search, served into the system prompt + an LLM-callable tool.

```mermaid
flowchart TB
    subgraph Sync["Sync (daily 02:00 + on first chat start)"]
        S1[SyncStoreKnowledgeJob]
        S2[Per-item:<br/>SummariseKnowledgeItemJob]
        S3[GPT-4.1-mini summary]
        S4[OpenAI<br/>text-embedding-3-small]
        S5[(store_knowledge<br/>summary + embedding)]
        S1-->S2-->S3-->S5
        S2-->S4-->S5
    end

    subgraph Retrieve["Retrieve (per chat turn)"]
        R1[User message]
        R2[FULLTEXT MATCH AGAINST<br/>top 40 candidates]
        R3[Embed query<br/>Redis cache 1h]
        R4[Cosine vs candidates]
        R5[Score = 0.6·sem + 0.3·ft<br/>+ 0.1·recency + intent boost]
        R6[Top N → 1200 tok block]
        R1-->R2-->R4
        R1-->R3-->R4-->R5-->R6
    end

    Sync -. populates .-> Retrieve

    subgraph Tool["Active path"]
        T1[OpenAI calls<br/>search_knowledge_base]
        T2[Same hybrid query]
        T3[Returns results to model]
        T1-->T2-->T3
    end

    Retrieve --> SYS[System prompt KNOWLEDGE block]
    Tool --> TURN[On-demand top-up<br/>during stream]
```

**Why hybrid:** FULLTEXT catches exact terms, embeddings catch paraphrases ("Scott's story" vs "biography"). Intent map acts as a boost, not a hard filter — high-relevance pages still surface on `unknown` intent.

---

## 11. Intent Detection + Prompt Assembly

```mermaid
flowchart LR
    A[Sanitized message] --> B[Keyword fast path]
    B --> C{Confidence<br/>≥ 0.65?}
    C -->|yes| D[Return IntentDTO]
    C -->|no| E[OpenAI classifier<br/>JSON mode]
    E --> D
    D --> F[Sales context priors<br/>cart < free-ship → upsell]
    F --> G[Cached 5 min]
    G --> H[PromptBuilder]
    H --> I[System prompt<br/>+ Resolved Context<br/>+ Knowledge<br/>+ Upsell block<br/>+ Locale rule<br/>+ History tail<br/>+ User message]
```

**Intent taxonomy** (drives prompt blocks + tool hints):
`greeting`, `order_tracking`, `refund_policy`, `shipping_question`, `cart_help`, `recommendation`, `product_support`, `upsell_opportunity`, `cross_sell_opportunity`, `unknown`.

**Prompt budget guard:** hard token cap via `sales.prompt_guard.system_prompt_max_tokens` — truncates with a warning rather than blowing the context window.

---

## 12. Data Model (Entity Relationships)

```mermaid
erDiagram
    ai_conversations ||--o{ ai_messages : has
    ai_conversations ||--o| ai_customer_sessions : "session_id"
    ai_conversations ||--o{ ai_leads : "session_id"
    shop_settings ||--o{ ai_conversations : "shop_domain"
    shop_settings ||--o{ store_knowledge : "shop_domain"
    store_knowledge ||--o| store_knowledge : "embedding vec"

    ai_conversations {
        uuid session_id PK
        string shop_domain
        string status "active|ended|escalated"
        string locale
        json metadata
        timestamp started_at
        timestamp ended_at
    }
    ai_messages {
        bigint id PK
        bigint ai_conversation_id FK
        string role "user|assistant|tool"
        text message
        string intent
        int prompt_tokens
        int completion_tokens
        int latency_ms
        json metadata
    }
    ai_leads {
        bigint id PK
        uuid session_id
        string email
        string status "new|recovery_sent|converted|unsubscribed"
        json cart_snapshot
        string source
    }
    ai_customer_sessions {
        uuid session_id PK
        string customer_access_token
        string refresh_token
        timestamp expires_at
        timestamp refresh_token_expires_at
    }
    store_knowledge {
        bigint id PK
        string shop_domain
        string content_type "page|policy|blog|faq|product|url"
        string title
        text summary
        json embedding
        timestamp embedded_at
    }
    shop_settings {
        bigint id PK
        string shop_domain
        string persona_name
        string brand_color
        json welcome_messages
    }
```

---

## 13. Self-Heal Mechanism (Stale `session_id`)

**Problem:** Dev backend URL swap → fresh DB → widget's cached `session_id` in localStorage no longer exists → backend hard 404 → "Conversation not found" until user clears localStorage.

**Fix:** `ConversationService::adoptSession(sessionId, shopDomain, …)` — `firstOrCreate` on `session_id`. Both `/stream` and `/message` adopt on miss instead of 404. Explicitly ended conversations still 404 (intentional close).

```mermaid
flowchart LR
    A[/stream or /message] --> B[findBySession]
    B --> C{Found?}
    C -->|yes| D{isActive?}
    C -->|no| E[adoptSession<br/>firstOrCreate<br/>metadata.adopted = true]
    E --> F[Proceed with turn]
    D -->|yes| F
    D -->|no — ended| G[404 conversation_not_found<br/>intentional close]
```

Result: zero "Conversation not found" UX failures after backend URL changes. Adopted rows are logged + tagged for analytics filtering.

---

## 14. Async Job Catalogue

Redis-backed, separate queues per workload for isolation.

| Job | Queue | Trigger | What it does |
|---|---|---|---|
| `GenerateConversationSummaryJob` | `ai` | On `/chat/end` | LLM summary of full transcript for admin dashboard |
| `SyncStoreKnowledgeJob` | `sync` | Schedule daily 02:00 + first chat per shop | Iterate pages + blogs + products + policies → fan out summarisers |
| `SummariseKnowledgeItemJob` | `sync` | Fanned from sync | GPT-4.1-mini summary + embedding for one item |
| `SendAbandonRecoveryEmailJob` | `recovery` | On `/chat/end` if lead captured | Delayed 30 min, re-checks lead status before sending |
| `StoreConversionEventJob` | `analytics` | On `/analytics/event` | Persists funnel events asynchronously |
| `NotifyEscalationJob` | `ai` | On `/chat/escalate` | Slack / email alert to support team |

---

## 15. Configuration Surface

Two files own the runtime knobs. Everything sensitive lives in `.env`; the configs map env vars to typed defaults.

### `config/chatbot.php` — chat engine knobs
- `enabled`, `models` (default / complex / classifier)
- `tokens` (input + output budget, history tail length)
- `message` (max + min length)
- `rate_limits` (per-session, per-IP per-min/day)
- `intent` (confidence threshold, cache TTL)
- `prompts.system_template` (Blade view)
- `safety` (content policy, jailbreak filters)
- `mcp` (endpoints, timeouts, cache TTLs, retry policy)
- `oauth` (client id/secret, redirect URI, scopes, PKCE TTL, token TTLs)
- `queue` (connection, queue name)

### `config/sales.php` — sales engine knobs
- `queue` (connection, sales/recovery/sync/analytics queue names)
- `triggers` (TTL, page types, trigger types, event types)
- `leads` (sources, statuses, recovery delay, rate limit)
- `upsell` (free-shipping threshold, gap visibility, product limit)
- `knowledge` (admin page size, intent→content_type map, prompt block max tokens, embedding model, search limit, retrieval weights)
- `prompt_guard` (system prompt hard token cap)
- `analytics` (queue, retention)
- `locale` (fallback, cache prefix + TTL)

---

## 16. Safety, Observability, and Cost Guards

| Guard | Mechanism |
|---|---|
| Jailbreak / unsafe input | `SafetyService::assertSafe` — pattern + LLM judge |
| Rate limits | per-session + per-IP throttles on every chat route |
| Prompt blow-out | `system_prompt_max_tokens` hard cap |
| Tool runaway | `MAX_TOOL_LOOPS = 4` per turn |
| MCP timeouts | per-tool `timeout_ms` in `config/chatbot.php` |
| Token spend | OpenAI usage stamped onto every `ai_messages` row (`prompt_tokens`, `completion_tokens`) |
| Latency | per-turn `latency_ms` + tool-level metrics in analytics |
| Errors | All `AIException` mapped to typed `error_code` + structured log channel `ai` |
| OAuth replay | PKCE state cached + read with `Cache::get` (prefetch-safe), single-use semantics |
| Auth secrets | Customer tokens persisted server-side, never sent back to the widget |

---

## 17. Deployment Topology

```mermaid
flowchart LR
    DEV[Dev branch] --> CI[GitHub Actions]
    CI --> DEVENV[Dev server<br/>scottmobileapp.24livehost.com<br/>PHP 8.3.30]
    CI --> PROD[Prod server<br/>PHP 8.5]

    subgraph DevServer
        NGINX1[Nginx]
        PHPFPM1[php-fpm]
        Q1[Horizon · Redis]
        DB1[(MySQL)]
        NGINX1 --> PHPFPM1
        PHPFPM1 --> Q1
        PHPFPM1 --> DB1
    end

    DEVENV --- DevServer
```

Deploy checklist after backend change:
1. `php artisan migrate`
2. `php artisan config:clear && php artisan cache:clear`
3. Restart php-fpm (kills opcache + workers)
4. Restart Horizon (queue workers pick up new code)

---

## 18. Frontend Contract Highlights

The Shopify theme widget owns the UX. The backend exposes a deliberately small, stable contract.

| Frontend action | Backend call | Notes |
|---|---|---|
| Boot widget | `POST /chat/start` | Receives session_id + persona / branding |
| Send message | `POST /chat/stream/{session}` | SSE stream. Read with `fetch + ReadableStream`, not legacy `EventSource` |
| Auth prompt | open popup → `/oauth/customer/start` | Listen for `postMessage scs_oauth_done` → call `/status` → flip UI |
| Resume after refresh | reuse cached `session_id` | Backend self-heals if id is unknown |
| End chat | `POST /chat/end` | Triggers summary + recovery email window |

---

## 19. Roadmap / Extensibility Hooks

| Direction | Hook | Notes |
|---|---|---|
| New tool | Add to `ToolDefinitions::all()` + handler in `ToolExecutor::executeInternal/Storefront/Customer` | Schema-driven — OpenAI sees it automatically |
| New SSE chunk | Add type to `ChunkEmitter` + frontend renderer | Backend contract is additive |
| Multi-shop | Already keyed on `shop_domain` end-to-end | New shop → first chat → auto-sync |
| pgvector migration | Swap `json embedding` for native vector | Only the cosine path changes |
| Voice / multimodal | New route reuses `StreamingService` core | Chunk types extend cleanly |

---

## 20. File Index (where to look)

```
app/
├─ Http/Controllers/Api/V1/AI/
│   ├─ ChatController.php          # start / message / history / end / escalate
│   ├─ StreamController.php        # SSE entry
│   └─ CustomerOAuthController.php # PKCE start / callback / status
├─ Http/Requests/AI/               # FormRequest validators
├─ Services/AI/
│   ├─ ChatbotService.php          # orchestration for non-streamed turns
│   ├─ StreamingService.php        # SSE + tool loop
│   ├─ ConversationService.php     # persistence + self-heal (adoptSession)
│   ├─ IntentDetectionService.php  # hybrid intent classifier
│   ├─ PromptBuilderService.php    # message[] assembly + budget guard
│   ├─ MCP/
│   │   ├─ McpClient.php                  # JSON-RPC transport
│   │   ├─ StorefrontMcpClient.php
│   │   ├─ CustomerMcpClient.php
│   │   ├─ CustomerAccountGraphClient.php # 401 fallback
│   │   └─ Mappers/                       # MCP/GraphQL → DTOs
│   ├─ Tools/
│   │   ├─ ToolDefinitions.php     # OpenAI tools[] schema
│   │   └─ ToolExecutor.php        # dispatcher
│   ├─ Streaming/ChunkEmitter.php  # SSE writer
│   └─ ChatSessionContext.php
├─ Services/Sales/
│   ├─ ProactiveTriggerService.php
│   ├─ LeadCaptureService.php
│   ├─ UpsellService.php
│   └─ StoreKnowledgeService.php   # hybrid search + sync
├─ Models/
│   ├─ AiConversation.php
│   ├─ AiMessage.php
│   ├─ AiLead.php
│   ├─ AiCustomerSession.php
│   ├─ StoreKnowledge.php
│   └─ ShopSetting.php
├─ Jobs/AI/ + Jobs/Sales/          # async work
└─ DTOs/Chat/ + DTOs/AI/           # typed payloads

config/
├─ chatbot.php                     # chat + MCP + OAuth knobs
└─ sales.php                       # triggers, leads, upsell, knowledge knobs

routes/
└─ api_v1.php                      # /api/v1/ai/* registrations

docs/ai-chatbot/                   # phase docs + deployment + troubleshooting
```

---

## 21. Talking Points for the Demo

**Why this design**

1. **Streaming first.** SSE keeps perceived latency low — the user sees text within ~400 ms of pressing send.
2. **Tools, not prompt stuffing.** Catalog, cart, and orders are live tool calls — no stale product data baked into the prompt.
3. **Hybrid retrieval.** Keyword + embeddings + intent boost — the bot can answer brand and lore questions without hallucinating.
4. **Two MCP surfaces with graceful degradation.** Public catalog (Storefront) + private orders (Customer Account) with GraphQL fallback. Never a dead end.
5. **Self-healing session.** Frontend can rotate localStorage — backend won't 404 in their face.
6. **Cost & latency bounded.** Tool loop cap, prompt cap, per-route rate limits, response token budget.
7. **Observable.** Every turn lands in `ai_messages` with token + latency stamps. Analytics events ship to a separate queue.
8. **Scoped widgets, multi-shop ready.** `shop_domain` everywhere. New brand → first chat → auto-sync.

**What's next**

- Frontend wiring of the `auth_required` chunk into a smooth popup flow (in progress).
- Knowledge expansion to merchant-uploaded PDFs / docs.
- Analytics dashboard surfacing top intents, deflection rate, upsell uplift.
- A/B test framework for persona + welcome message variants.

---

*Last updated: 2026-06-15.*
