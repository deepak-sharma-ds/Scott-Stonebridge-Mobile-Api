# Configuration Reference

All AI chatbot and sales agent configuration is split across two files: `config/chatbot.php` (Phase 1) and `config/sales.php` (Phase 2). Every value reads from an environment variable with a sensible default. Never hardcode thresholds in services — use these config keys.

---

## Phase 1 Config (`config/chatbot.php`)

### Feature Toggle

| Key | Env var | Default | Description |
|---|---|---|---|
| `chatbot.enabled` | `CHATBOT_ENABLED` | `true` | Master switch. Set to false to disable all AI endpoints |

### Model Selection

| Key | Env var | Default | Description |
|---|---|---|---|
| `chatbot.models.default` | `OPENAI_MODEL` | `gpt-4.1-mini` | Default model for chat completions |
| `chatbot.models.complex` | `OPENAI_COMPLEX_MODEL` | `gpt-4.1` | Model for complex reasoning (reserved) |
| `chatbot.models.classifier` | `OPENAI_MODEL` | `gpt-4.1-mini` | Model for intent classification fallback |

### Token Budgets

| Key | Env var | Default | Description |
|---|---|---|---|
| `chatbot.tokens.input_budget` | `CHATBOT_TOKEN_BUDGET_INPUT` | `3500` | Max input tokens per OpenAI call |
| `chatbot.tokens.output_budget` | `CHATBOT_TOKEN_BUDGET_OUTPUT` | `600` | Max output tokens per OpenAI call |
| `chatbot.tokens.history_tail` | `CHATBOT_HISTORY_TAIL` | `10` | Number of recent messages injected into prompt |

### Message Constraints

| Key | Env var | Default | Description |
|---|---|---|---|
| `chatbot.message.max_length` | `CHATBOT_MESSAGE_MAX_LENGTH` | `2000` | Max user message length in characters |
| `chatbot.message.min_length` | — | `1` | Min user message length |

### Rate Limits (internal, separate from HTTP throttles)

| Key | Env var | Default | Description |
|---|---|---|---|
| `chatbot.rate_limits.per_session_per_minute` | `CHATBOT_RATE_LIMIT_PER_SESSION` | `20` | OpenAI calls per session per minute (SafetyService) |
| `chatbot.rate_limits.per_ip_per_minute` | `CHATBOT_RATE_LIMIT_PER_IP` | `60` | OpenAI calls per IP per minute |
| `chatbot.rate_limits.per_ip_per_day` | — | `1000` | Daily cap per IP |

### Intent Detection

| Key | Env var | Default | Description |
|---|---|---|---|
| `chatbot.intent.confidence_threshold` | `CHATBOT_INTENT_CONFIDENCE_THRESHOLD` | `0.65` | Below this → unknown intent |
| `chatbot.intent.cache_ttl` | — | `300` | Redis cache TTL (seconds) for intent results |

### Queue (Phase 1)

| Key | Env var | Default | Description |
|---|---|---|---|
| `chatbot.queue.connection` | `CHATBOT_QUEUE_CONNECTION` | `redis` | Queue driver for AI jobs |
| `chatbot.queue.name` | `CHATBOT_QUEUE_NAME` | `ai` | Queue name for GenerateConversationSummaryJob |

### Escalation

| Key | Env var | Default | Description |
|---|---|---|---|
| `chatbot.escalation.email` | `CHATBOT_ESCALATION_EMAIL` | `null` | Email address for escalation notifications |
| `chatbot.escalation.slack_webhook` | `CHATBOT_ESCALATION_SLACK_WEBHOOK` | `null` | Slack webhook URL for escalation alerts |

### Context / Recommendations

| Key | Env var | Default | Description |
|---|---|---|---|
| `chatbot.context.cache_ttl` | `CHATBOT_CONTEXT_CACHE_TTL` | `180` | Shopify context cache TTL in seconds |
| `chatbot.recommendations.limit` | `CHATBOT_RECOMMENDATION_LIMIT` | `6` | Max products to search from Shopify |

---

## Phase 2 Config (`config/sales.php`)

### Queue Names

| Key | Env var | Default | Description |
|---|---|---|---|
| `sales.queue.connection` | `CHATBOT_SALES_QUEUE_CONNECTION` | `redis` | Queue driver (inherits chatbot default) |
| `sales.queue.sales` | `CHATBOT_SALES_QUEUE` | `sales` | Queue for sales events (Phase A stub) |
| `sales.queue.recovery` | `CHATBOT_RECOVERY_QUEUE` | `recovery` | Queue for abandon recovery emails |
| `sales.queue.sync` | `CHATBOT_SYNC_QUEUE` | `sync` | Queue for knowledge sync jobs |
| `sales.queue.analytics` | `CHATBOT_ANALYTICS_QUEUE` | `analytics` | Queue for conversion event jobs |

### Proactive Triggers (Phase A)

| Key | Env var | Default | Description |
|---|---|---|---|
| `sales.triggers.session_fired_ttl` | `SALES_TRIGGER_FIRED_TTL` | `86400` | Seconds before a fired trigger can fire again for same session |

### Lead Capture (Phase B)

| Key | Env var | Default | Description |
|---|---|---|---|
| `sales.leads.recovery_delay_minutes` | `SALES_RECOVERY_DELAY_MINUTES` | `30` | Minutes to delay abandon recovery email after session end |

### Upsell Engine (Phase C)

| Key | Env var | Default | Description |
|---|---|---|---|
| `sales.upsell.default_free_shipping_threshold` | `CHATBOT_DEFAULT_FREE_SHIP_THRESHOLD` | `50.00` | Fallback free-shipping threshold (major currency unit) |
| `sales.upsell.max_results` | `SALES_UPSELL_MAX_RESULTS` | `3` | Max upsell suggestions returned per request |
| `sales.upsell.cache_ttl` | `SALES_UPSELL_CACHE_TTL` | `600` | Shopify productRecommendations cache TTL in seconds |
| `sales.upsell.free_ship_gap_visibility` | `SALES_FREE_SHIP_GAP_VISIBILITY` | `0.20` | Only surface free-ship gap when within 20% of threshold |

### Store Knowledge (Phase D)

| Key | Env var | Default | Description |
|---|---|---|---|
| `sales.knowledge.sync_hour` | `KNOWLEDGE_SYNC_HOUR` | `2` | Hour of day (0–23) for daily knowledge sync |
| `sales.knowledge.cache_ttl` | `SALES_KNOWLEDGE_CACHE_TTL` | `86400` | Redis knowledge index TTL in seconds |
| `sales.knowledge.item_summary_max_tokens` | `SALES_KNOWLEDGE_ITEM_TOKENS` | `300` | Max tokens per knowledge item summary |
| `sales.knowledge.prompt_block_max_tokens` | `SALES_KNOWLEDGE_PROMPT_TOKENS` | `500` | Max tokens for injected knowledge block in prompt |
| `sales.knowledge.admin_page_size` | `SALES_KNOWLEDGE_PAGE_SIZE` | `50` | Shopify Admin API pagination size for sync |

### Locale Support (Phase F)

| Key | Env var | Default | Description |
|---|---|---|---|
| `sales.locale.fallback` | `CHATBOT_FALLBACK_LOCALE` | `en` | Last-resort locale when all others fail |
| `sales.locale.cache_prefix` | — | `ai:locale` | Redis key prefix for per-session locale |
| `sales.locale.cache_ttl` | `SALES_LOCALE_CACHE_TTL` | `7200` | Locale cache TTL in seconds (2 hours) |

### Prompt Budget Guard (Phase 2)

| Key | Env var | Default | Description |
|---|---|---|---|
| `sales.prompt_guard.system_prompt_max_tokens` | `SALES_SYSTEM_PROMPT_MAX_TOKENS` | `800` | Warn when system prompt exceeds this token estimate |

---

## Full `.env` Reference

```dotenv
# ─── OpenAI ───────────────────────────────────────────────
OPENAI_API_KEY=sk-...
OPENAI_ORGANIZATION=
OPENAI_MODEL=gpt-4.1-mini
OPENAI_COMPLEX_MODEL=gpt-4.1

# ─── Phase 1: Core Chatbot ────────────────────────────────
CHATBOT_ENABLED=true
CHATBOT_TOKEN_BUDGET_INPUT=3500
CHATBOT_TOKEN_BUDGET_OUTPUT=600
CHATBOT_HISTORY_TAIL=10
CHATBOT_MESSAGE_MAX_LENGTH=2000
CHATBOT_INTENT_CONFIDENCE_THRESHOLD=0.65
CHATBOT_RATE_LIMIT_PER_SESSION=20
CHATBOT_RATE_LIMIT_PER_IP=60
CHATBOT_CONTEXT_CACHE_TTL=180
CHATBOT_RECOMMENDATION_LIMIT=6
CHATBOT_QUEUE_CONNECTION=redis
CHATBOT_QUEUE_NAME=ai
CHATBOT_ESCALATION_EMAIL=support@yourstore.com
CHATBOT_ESCALATION_SLACK_WEBHOOK=

# ─── Phase 2: Sales Agent ─────────────────────────────────
CHATBOT_SALES_QUEUE_CONNECTION=redis
CHATBOT_SALES_QUEUE=sales
CHATBOT_RECOVERY_QUEUE=recovery
CHATBOT_SYNC_QUEUE=sync
CHATBOT_ANALYTICS_QUEUE=analytics
SALES_TRIGGER_FIRED_TTL=86400
SALES_RECOVERY_DELAY_MINUTES=30
CHATBOT_DEFAULT_FREE_SHIP_THRESHOLD=50.00
SALES_UPSELL_MAX_RESULTS=3
SALES_UPSELL_CACHE_TTL=600
SALES_FREE_SHIP_GAP_VISIBILITY=0.20
KNOWLEDGE_SYNC_HOUR=2
SALES_KNOWLEDGE_CACHE_TTL=86400
SALES_KNOWLEDGE_ITEM_TOKENS=300
SALES_KNOWLEDGE_PROMPT_TOKENS=500
SALES_KNOWLEDGE_PAGE_SIZE=50
CHATBOT_FALLBACK_LOCALE=en
SALES_LOCALE_CACHE_TTL=7200
SALES_SYSTEM_PROMPT_MAX_TOKENS=800

# ─── Shopify ──────────────────────────────────────────────
SHOPIFY_API_KEY=
SHOPIFY_API_SECRET=
SHOPIFY_STORE_DOMAIN=yourstore.myshopify.com
SHOPIFY_ACCESS_TOKEN=
SHOPIFY_API_VERSION=2024-10
SHOPIFY_STOREFRONT_ACCESS_TOKEN=
```
