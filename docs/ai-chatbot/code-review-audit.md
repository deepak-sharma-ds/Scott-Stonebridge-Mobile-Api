# AI Chatbot — Code Review & Optimization Audit

**Date:** 2026-08-19
**Scope:** Full flow review of the AI chatbot (Phase 1 chat + Phase 2 sales agent), static/hardcoded config, existing `Configuration` DB model, knowledge-base search/RAG accuracy, and the customer double-login issue.
**Method:** Static code review only. No code changes made.

---

## 1. Executive Summary

The chatbot's core architecture (Controller → Service → Tool/MCP → OpenAI) is layered cleanly and most config already flows through `config/chatbot.php` / `config/sales.php` with sane env defaults. The real problems are narrower than "the system is broken everywhere":

1. **~25 values are hardcoded** in class bodies instead of config (rate limits, cache TTLs, confidence scores, truncation lengths) — inconsistent with the rest of the codebase's own discipline.
2. **The existing `Configuration` model is not ready to host chatbot settings as-is** — no caching, no type casting, no shop-scoping, and (surprisingly) no migration file on record.
3. **The "hallucinate / no info found" symptom has three concrete, fixable root causes**, not a vague "AI doesn't understand data" problem: a blind tail-truncation bug, silent degradation when the embeddings call fails, and no chunking of long documents (§7 of the raw audit / §4 below).
4. **The double-login issue has one exact root cause**: the widget already sends `shopify_customer_id`/logged-in flag, but that signal is never converted into a Shopify Customer Account access token — auth is 100% independent, keyed by an ephemeral chat session ID, not the storefront session.
5. The system is **not overly complex for what it does** (RAG + tool-calling + streaming + OAuth is inherently multi-part), but it is under-instrumented: several failure modes degrade silently with only a log line, so you can't currently tell *from the app* when retrieval degraded vs. when there's genuinely no knowledge.

---

## 2. Architecture Overview (for reference)

```
Storefront widget
   │
   ├─ POST /ai/chat/start ─────────────► ChatController::start
   ├─ POST /ai/chat/message ───────────► ChatController::message ─► ChatbotService (non-streamed)
   ├─ POST /ai/chat/stream/{session} ──► StreamController::stream ─► StreamingService (production path)
   └─ /ai/oauth/customer/* ────────────► CustomerOAuthController (Shopify Customer Account OAuth/PKCE)

StreamingService::stream()
   1. Load/self-heal conversation (ConversationService)
   2. SafetyService: sanitize / assertSafe / assertWithinLimits
   3. IntentDetectionService::detect
   4. CustomerPersonalizationService (greeting/recommendation/upsell intents)
   5. PromptBuilderService::build  →  system.blade.php
        - Shopify context
        - Upsell context
        - Store knowledge (StoreKnowledgeService)
        - Customer context
        - Locale rule
   6. runToolLoop() → OpenAI streamed completion, tool calls dispatched via ToolExecutor
        - executeStorefrontMcp()  → StorefrontMcpClient (catalog/cart/policy)
        - executeCustomerMcp()   → CustomerMcpClient (orders) — gated on customerAccessToken
        - executeInternal()      → search_knowledge_base, quick replies, upsell
```

Knowledge ingestion is a separate pipeline: `StoreKnowledgeService::syncAll()` pulls Shopify pages/articles/policies/products/sitemap URLs, and `SummariseKnowledgeItemJob` compresses each into a single ≤300-token AI-generated summary stored in `store_knowledge`.

This shape is standard for a RAG + tool-calling assistant — the complexity is proportionate to the feature set (streaming, multi-tool MCP integration, OAuth, hybrid retrieval). The issues below are localized bugs and config hygiene gaps, not evidence the whole design needs to be replaced.

---

## 3. Hardcoded / Static Values That Should Move to Config

These are literal values sitting in class bodies instead of `config('chatbot.*')` / `config('sales.*')`, which is otherwise the codebase's own convention (`config/chatbot.php` and `config/sales.php` explicitly comment "never hardcode thresholds in services").

| # | Location | Hardcoded value | Should become |
|---|---|---|---|
| 1 | `app/Providers/AppServiceProvider.php:343` | `Limit::perMinute(30)` (`ai-chat-stream`) | config-driven rate limit, like `ai-chat-message` already is (line 327-328) |
| 2 | `AppServiceProvider.php:355` | `Limit::perMinute(30)` (`ai-triggers`) | config |
| 3 | `AppServiceProvider.php:364` | `Limit::perMinute(60)` (`ai-triggers-event`) | config |
| 4 | `AppServiceProvider.php:373` | `Limit::perMinute(5)` (`ai-lead-capture`) | config — `config/sales.php:70` documents this as a comment but never actually reads it |
| 5 | `AppServiceProvider.php:382` | `Limit::perMinute(20)` (`ai-upsell`) | config |
| 6 | `AppServiceProvider.php:392` | `Limit::perMinute(120)` (`ai-analytics-event`) | config |
| 7 | `AppServiceProvider.php:398` | `Limit::perMinute(30)` (`ai-knowledge`) | config |
| 8 | `AppServiceProvider.php:407` | `Limit::perMinute(10)` (`ai-oauth-start`) | config |
| 9 | `AppServiceProvider.php:416` | `Limit::perMinute(60)` (`ai-mcp`) | config |
| 10 | `app/Services/AI/StreamingService.php:388` | `usleep(200_000 * $attempt)` | config (retry loop count is already config-driven; the delay isn't) |
| 11 | `app/Services/AI/MCP/McpClient.php:66` | `->retry(2, 200, …)` | config (contrast: `chatbot.mcp.timeout_ms`/`retry_on_status` in the same file already are config) |
| 12 | `app/Services/AI/ProductRecommendationService.php:57` | `Cache::remember($key, 300, …)` | config |
| 13 | `ProductRecommendationService.php:163` | `array_slice($kept, 0, 6)` | config |
| 14 | `app/Services/AI/IntentDetectionService.php:161` | `confidence: 0.85` | config |
| 15 | `IntentDetectionService.php:169` | `0.3` / `0.55` | config |
| 16 | `IntentDetectionService.php:105-108` | `confidence: 0.7` | config |
| 17 | `IntentDetectionService.php:183` | `temperature: 0` | intentional per `config/chatbot.php:46-49` comment — leave as-is, but note it explicitly bypasses `chatbot.generation.temperature` |
| 18 | `IntentDetectionService.php:206,225` | `0.6` / `max(0.5, …)` fallback confidences | config |
| 19 | `app/Services/AI/ShopifyContextService.php:26` | `POLICY_SUMMARY_MAX_CHARS = 600` | config |
| 20 | `ShopifyContextService.php:137` | `mb_strimwidth(..., 0, 400, '…')` | config |
| 21 | `ShopifyContextService.php:198-207` + `ProductRecommendationService.php:166-176` | duplicated currency→country map | config (single source, referenced from both) |
| 22 | `app/Services/AI/Tools/ToolExecutor.php:39-53` | `RATE_LIMIT_TTL=60`, `RATE_LIMIT_MAX=60`, `SESSION_CART_TTL=604800` | config |
| 23 | `CustomerAccountGraphClient.php:28`, `CustomerMcpClient.php:14`, `CustomerOAuthController.php:29` | `DISCOVERY_CACHE_TTL = 3600` duplicated 3x | config (single value, one source) |
| 24 | `app/Services/AI/CustomerPersonalizationService.php:28-30` | `CACHE_TTL=1800`, `RECENT_LIMIT=3` | config |
| 25 | `resources/views/ai/prompts/system.blade.php` | full persona/rules text | not a simple config value, but currently requires a code deploy to change tone/policy — worth a separate decision on whether it belongs in DB-editable content |

**Note:** items 21 and 23 are actual duplication bugs (same literal copy-pasted in 2-3 files) — worth fixing regardless of where the value ends up living, since they can silently drift apart.

---

## 4. Where Static Values Should Actually Live: `Configuration` Model Review

You asked to route chatbot settings through the existing `Configuration` model instead of `.env`. Here's exactly how it works today, and what's missing before it can safely take on this job.

### 4.1 Current implementation

`app/Models/Configuration.php`:
- Table `configurations`, no timestamps, `$fillable = ['name','value','title','input_type','description','params','editable','order','weight']`.
- `Configuration::getConfig($key)` — runs `Configuration::pluck('value', 'name')` (loads the **entire table** every call) then does an array lookup; returns `''` if the key doesn't exist.
- `saveConfig($key, $value)` — `updateOrCreate(['name' => $key], ['value' => $value])`.
- `init()` — bulk-loads every row and calls `\Config::set($name, $value)` for each, making DB rows readable via Laravel's normal `config('Name.key')` helper for the rest of the request.
- `getprefix()` — derives distinct namespace prefixes (text before first `.` in `name`) for the admin settings menu.
- `moveUp()`/`moveDown()` — admin drag-reorder support.
- **No caching anywhere.** **No value casting** — `value` is always a raw string; every caller does its own `(int)`/`(bool)` cast.
- **No shop-scoping column** — this is a single global config bag, no `shop_domain`.

### 4.2 How it's wired into every request

`app/Providers/AppServiceProvider.php:424-436` runs `configHandler()` from `boot()` on **every single HTTP request**:

```php
private function configHandler()
{
    try {
        \DB::connection()->getPdo();
        if (\Schema::hasTable('configurations')) {
            $configuration = new Configuration;
            $configuration->init();
        }
    } catch (\Exception $e) {
        \Log::info('Configuration is not loaded.');
    }
}
```

That's a `Schema::hasTable()` check + a full-table `pluck()` + N `\Config::set()` calls before any controller code runs, with zero caching. Chatbot code calls config dozens of times per turn (intent detection, prompt building, tool execution) — this pattern would need to change before adding chatbot's config volume onto it.

### 4.3 Real usage examples elsewhere in the codebase

- `app/Console/Commands/GenerateAvailabilityFromTemplates.php:41` — `(int) Configuration::getConfig('Availability.auto_generate')`, dot-namespaced key, manual cast, no default handling (empty string coerces to `0`).
- `app/Helpers/helpers.php:26-31` — `getConfigurationMenu()` calls `(new Configuration())->getprefix()` to build the admin sidebar.
- `app/Http/Controllers/Admin/ConfigurationsController.php` — full CRUD admin UI: list/filter, bulk-edit-by-prefix (with checkbox/multiple_checkbox/image `input_type` coercion), add/edit/delete, reorder, image upload for config-type "image".

**Naming convention:** dot-namespaced strings in the `name` column, e.g. `Availability.auto_generate` — prefix groups related settings for the admin UI.

### 4.4 Gaps to close before migrating chatbot config here

1. **No migration file exists** for `configurations` in `database/migrations/` — it's a legacy table. Before moving chatbot settings in, add a proper migration so the schema is under version control.
2. **Add caching.** `getConfig()` doing a full-table read per call is fine at today's low call volume (admin settings, checked rarely) but not for a hot path called dozens of times per chat turn. Needs a `Cache::remember` layer with sane invalidation on `saveConfig()`.
3. **Add type casting.** Chatbot config has floats (weights, temperature), ints (token budgets), bools (feature flags), and arrays/JSON (banned-pattern regex lists, currency→country maps). The model currently returns everything as a raw string — casting needs to happen once, in the model/repo, not ad hoc at every call site as `Configuration::getConfig()` is used today.
4. **Decide on namespace collision risk.** `init()` calls `\Config::set($name, $value)` globally — if a `configurations` row is ever named `chatbot.generation.temperature`, it would silently override the real `config/chatbot.php` value for the entire app, not just intentionally. Needs either a distinct prefix reserved for chatbot (e.g. `ChatbotConfig.*`) or a dedicated read path that doesn't go through the global `\Config::set()` merge.
5. **No shop-scoping.** The chatbot is multi-shop-aware (`StoreKnowledge.shop_domain`, `ShopSetting`), but `configurations` is a single global bag. If any chatbot setting needs to vary per shop, this table can't express that without a new column.
6. **Recommendation:** wrap the model in a small dedicated service (e.g. `ChatbotConfigService`) that owns caching + casting + key namespacing, rather than having chatbot services call `Configuration::getConfig()` directly the way `GenerateAvailabilityFromTemplates` does today. This also gives you one place to fix items 1-2 above without touching every call site.

---

## 5. Knowledge Base / Search (RAG) — Why Answers Are Inconsistent

This is the mechanism behind "ask about Scott, sometimes it works, sometimes it says no info found."

### 5.1 How it works today

- `StoreKnowledgeService::syncAll()` pulls the About page (and other pages/articles/policies/products/URLs) and dispatches `SummariseKnowledgeItemJob`, which calls OpenAI **once per document** to produce a single ≤300-token summary (`sales.knowledge.item_summary_max_tokens`). **The raw page content is never chunked** — a long "About Scott" page becomes exactly one row with one AI-compressed blurb. Any detail beyond what fits in that summary is permanently unavailable to retrieval, no matter how the search runs.
- At answer time, `getKnowledgeForPrompt()` runs a hybrid retrieval: FULLTEXT/LIKE keyword search UNION'd with cosine similarity against precomputed embeddings, scored as `fulltext_weight*ft + semantic_weight*cosine + recency_weight*decay + intent_boost`, filtered by `min_score` (default 0.05), sliced to top 8, rendered into a `STORE KNOWLEDGE:` prompt block (≤1200 tokens).
- The system prompt instructs the model: use STORE KNOWLEDGE first, then call `search_knowledge_base` if needed, and only say "I don't have that detail" if truly not present.

### 5.2 Root causes of the reported symptom

**(a) No chunking — single point of failure.** Because "About Scott" is one summarized row, if the summary happens to omit whatever detail the customer asks a follow-up about, there is no deeper passage to fall back to. Retrieval literally cannot find something that was compressed away at ingestion time. This explains "some info comes through, but a follow-up question hallucinates 'no info found'" — the follow-up detail was never stored anywhere retrievable.

**(b) Blind tail-truncation of the whole system prompt (High severity bug).** `PromptBuilderService::enforceSystemPromptBudget()` does:
```php
$trimmed = mb_substr($systemBody, 0, max(0, $maxChars)) . $marker;
```
The template places STORE KNOWLEDGE and the LANGUAGE RULE **near the very bottom**, after HARD RULES/TOOL USAGE/PRODUCTS. So whenever the rendered prompt exceeds the token budget (the code's own comment records this happening in production: "1071/800 in live smoke"), truncation deletes from the end — meaning **the store-knowledge block is the first thing silently dropped**, potentially mid-sentence. This is a direct, mechanical cause of "sometimes it has no knowledge to work from" — not an AI reasoning failure, a data-loss bug.

**(c) Silent degradation when the embeddings call fails.** If `embedQuery()` throws (OpenAI outage, transient error, bad key), it's caught and logged at `warning` level only, and every row's semantic score becomes `0.0`. Semantic weight is the single largest term in the scoring formula (default 0.6 of ~1.05 total). Losing it can push previously-qualifying rows below the `min_score` cutoff, thinning or emptying the knowledge block **with no visible signal to the caller** — and `search_knowledge_base` (the tool the model is told to call when unsure) hits the exact same code path, so it fails identically in the same request. Net effect: an intermittent embeddings hiccup produces a real, inconsistent "no info found" that has nothing to do with whether the data exists.

**(d) Ambiguous/greeting turns pull irrelevant "most recent" knowledge.** When intent is unknown/greeting, the content-type filter falls back to a catch-all covering every content type, and if there's no query to search on, the service falls back further to "most recently synced rows" — meaning unrelated content can get injected into context on turns where no knowledge was actually relevant, which can bias the model toward referencing the wrong material.

### 5.3 What this means for "does it understand the data"

The model isn't failing to "understand" retrieved content — in most of these cases, the content it needed either was compressed away at ingestion (a), was cut off before reaching the model (b), or was never retrieved to begin with because the embedding step silently failed (c). Fixing retrieval/truncation mechanics will resolve most of what currently reads as "hallucination."

### 5.4 Recommended fixes, in priority order
1. **Fix truncation to be block-aware, not a flat substring cut** — truncate/prioritize the *retrieved knowledge snippets* themselves (drop lowest-scored rows first) rather than chopping the fully-rendered prompt from the tail. At minimum, reorder the template so HARD RULES stay protected but STORE KNOWLEDGE truncates gracefully (e.g., drop rows, not characters).
2. **Chunk long documents** at ingestion instead of storing one summary per page — split by heading/section so a follow-up question about a *specific* detail on the About page has a matching passage to retrieve, not just a single top-level blurb.
3. **Surface embedding failures as a visible degraded-mode**, not just a log line — e.g., a request-scoped flag that the model/telemetry can see, so intermittent "no info found" answers during an outage are distinguishable from genuinely missing content.
4. **Tighten the greeting/unknown-intent fallback** so irrelevant "most recent rows" aren't injected into context when there's no real query to match against.

---

## 6. Double Customer Login — Root Cause and Fix Direction

**Symptom:** a customer already logged into the storefront is still asked to log in again inside the chat widget.

**Root cause, traced end-to-end:**
1. The widget *does* send the logged-in customer's identity (`context.customer.customerId` / `loggedIn` in `SendMessageRequest`, and `shopify_customer_id` at session start).
2. That signal is used for exactly one thing: a cosmetic `customer_logged_in: true/false` string injected into the prompt's context JSON (`ShopifyContextService::resolve()`). It is **never** converted into an actual Shopify Customer Account access token.
3. `ChatSessionContext` — the object the tool layer actually checks — is built with `customerAccessToken` defaulting to `null`, and nothing populates it from the storefront's known identity.
4. When a tool needs customer data (orders, etc.), `ToolExecutor::executeCustomerMcp()` checks `$ctx->customerAccessToken ?? resolveCustomerToken($sessionId, $shopDomain)`. `resolveCustomerToken()` looks up `AiCustomerSession` by the **chat's own ephemeral session ID** — not the storefront session — so on a brand-new chat (new tab, new session), no row exists yet, the token is always `null`, and the popup OAuth flow fires (`emitAuthRequired()` → `CustomerOAuthController::start()`), regardless of the storefront login state.
5. This is a known, accepted trade-off in the code/docs (`frontend-integration.md:16` documents "No customer auth | Shopify Customer Account API via PKCE OAuth popup" as the intended Phase-3 auth model), not an oversight — but the UX cost (repeat login every new chat session) was apparently not weighed against that trade-off.

**Fix directions:**
- **Best:** if the storefront theme has access to a live Shopify Customer Account token/session for the logged-in shopper, pass it through to seed `ChatSessionContext.customerAccessToken` directly, skipping the popup entirely when already authenticated on the site.
- **If no such token is obtainable client-side** (Shopify's Customer Account API may genuinely not expose one to theme JS), this is an architectural constraint, not a bug — but then the UX/copy should stop implying "you're logged in" state carries over, and the OAuth session lifetime (`AiCustomerSession`, ~13-day refresh window) could be persisted against a stable browser-level identifier instead of the ephemeral per-chat `session_id`, so at least repeat visits (not just repeat turns) don't need to re-auth.
- Either way, this needs a product decision (can the storefront realistically hand over a token?) before an engineering fix — the audit only establishes *why* it happens, which is: the two identity signals (storefront session, chat session) are completely disjoint today.

---

## 7. Other Bugs / Risks Found

| # | Issue | Severity | Location |
|---|---|---|---|
| 1 | System prompt truncation drops STORE KNOWLEDGE/LANGUAGE RULE first (see §5.2b) | High | `PromptBuilderService.php:275-297` |
| 2 | Silent semantic-search degradation on embedding failure (see §5.2c) | Medium | `StoreKnowledgeService.php:474-497` |
| 3 | FULLTEXT vs. LIKE-fallback scores aren't distinguishable downstream — scoring semantics silently change per-request based on transient MySQL behavior | Low/Medium | `StoreKnowledgeService.php:411-463` |
| 4 | `content_type` enum (`product`, `url`) only works because a later migration widened it — no app-level guard if migrations run out of order | Low | `StoreKnowledge.php:38-50` |
| 5 | Unknown/greeting intents fall back to whole-knowledge-base + "most recent rows," can inject irrelevant content | Low | `StoreKnowledgeService.php:256-273, 316-324` |
| 6 | Currency→country map duplicated verbatim in two files — will drift | Low | `ShopifyContextService.php:198-207`, `ProductRecommendationService.php:166-176` |
| 7 | `DISCOVERY_CACHE_TTL = 3600` duplicated in three files | Low | `CustomerAccountGraphClient.php:28`, `CustomerMcpClient.php:14`, `CustomerOAuthController.php:29` |
| 8 | Expired `ai_customer_sessions` rows (with encrypted tokens) are never purged — retention/hygiene concern, not correctness | Low | no cleanup job found across `app/Console/Commands`, `app/Jobs` |
| 9 | `docs/ai-chatbot/configuration.md` has drifted from actual defaults (e.g. doc says `output_budget` = 600, code default is 1100; doc says knowledge prompt block = 500 tokens, code default is 1200) | Low (doc hygiene) | `docs/ai-chatbot/configuration.md` vs `config/chatbot.php:37`, `config/sales.php:117` |

---

## 8. Is the System Over-Complicated?

Not structurally — a chatbot doing RAG + multi-tool MCP calls + streaming + OAuth genuinely has this many moving parts in any competent implementation, and the layering here (Controller → Service → Tool/MCP client → mapper DTOs) is a reasonable, maintainable split, not accidental complexity.

What reads as "complicated" is really **under-instrumentation**: several failure modes (embedding call fails, prompt gets truncated, MySQL fulltext falls back to LIKE) degrade silently with only a log line, so from the outside it looks like unpredictable AI behavior when it's actually a deterministic code path failing quietly. Fixing the visibility (§5.2c, §5.4.3) and the two concrete bugs (§5.2b, the double-login token gap) will likely resolve most of what currently feels like "the chatbot doesn't understand data" — the retrieval design itself is sound.

**Suggested priority order for follow-up work:**
1. Fix the tail-truncation bug (§5.2b) — small, contained, high-impact.
2. Add chunking to knowledge ingestion (§5.2a) — addresses the root cause of "some info missing."
3. Make embedding failures visible instead of silent (§5.2c).
4. Decide the double-login product question (§6) — needs a call on whether a storefront token can realistically be handed to the widget.
5. Consolidate hardcoded values into config (§3), and only then evaluate moving that config into an upgraded `Configuration` model (§4.4) once caching/casting/namespacing are addressed — moving live chatbot config onto today's uncached, uncast, unscoped model as-is would be a regression, not an improvement.

---

*This report reflects a static code review only; no runtime testing, load testing, or DB inspection of live `configurations`/`store_knowledge` row data was performed.*
