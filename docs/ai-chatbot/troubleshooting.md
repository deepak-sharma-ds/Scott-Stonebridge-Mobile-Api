# Troubleshooting

## Installation & Setup

**Problem: `composer install` fails with PHP version error**
```
Package requires PHP ^8.5
```
Fix: Ensure PHP 8.5 CLI is active. On Windows/Laragon, update `PATH`. Check: `php --version`.

---

**Problem: `phpredis` not found**
```
Class "Redis" not found
```
Fix: Install phpredis extension or switch to predis.
```dotenv
REDIS_CLIENT=predis
```
```bash
composer require predis/predis
```

---

**Problem: Migration fails with `Column already exists`**
Cause: Duplicate migration run.
Fix: `php artisan migrate:status` — identify failed migration. If column exists manually, drop it or skip the migration via `php artisan migrate --pretend`.

---

## AI Chat

**Problem: POST /api/v1/ai/chat/start returns 500**
Check `storage/logs/laravel.log` or `storage/logs/ai-*.log`.
Common causes:
- `OPENAI_API_KEY` not set → `AuthenticationException` from OpenAI SDK
- Redis not running → `ConnectionException` in CacheSessionLocale
- `ShopSetting` table doesn't exist → run `php artisan migrate`

---

**Problem: Chat returns "Conversation not found" (404)**
Cause: `session_id` from `/chat/start` not being sent to `/chat/message`. Verify frontend is storing and sending `data.session_id` from the start response.

---

**Problem: Intent always returns `unknown`**
Cause: `CHATBOT_INTENT_CONFIDENCE_THRESHOLD` too high, or OpenAI classifier not returning valid JSON.
Fix: Lower threshold to `0.5` in `.env`. Check `ai` log for `"Intent detection failed"` warnings.

---

**Problem: Streamed response cuts off / times out**
Cause: Nginx `fastcgi_buffering` is enabled on the stream endpoint.
Fix: Add `fastcgi_buffering off;` to the `/api/v1/ai/chat/stream` Nginx location block (see `deployment-production.md`).

---

**Problem: System prompt exceeds 800 tokens warning in logs**
```
[ai] WARNING System prompt budget exceeded: 1050 tokens
```
Cause: Store knowledge block too large, or multiple upsell suggestions injected.
Fix: Lower `SALES_KNOWLEDGE_PROMPT_TOKENS` (default 500) or `SALES_SYSTEM_PROMPT_MAX_TOKENS` (default 800) in `.env`. Or prune knowledge items with short summaries.

---

## Locale Resolution

**Problem: Locale resolves to 'en' instead of expected locale**
Debug steps:
1. Check `Accept-Language` header is being sent from frontend
2. Verify `ShopSetting` row exists for the shop: `SELECT * FROM shop_settings WHERE shop_domain = 'yourstore.myshopify.com';`
3. Check `allowed_locales_json` — if set, the locale must be in the list
4. Check Redis: `GET ai:locale:{session_id}` (via redis-cli)

---

**Problem: Welcome message not appearing**
Causes:
- `welcome_messages_json` column is null or JSON doesn't have the resolved locale key
- Welcome message text is empty/whitespace

Fix: `SELECT welcome_messages_json FROM shop_settings WHERE shop_domain = '...';` — verify JSON contains locale key with non-empty value.

---

## Queues & Jobs

**Problem: Jobs stuck in queue, not processing**
Fix: Start queue worker: `php artisan queue:work redis --queue=ai,sales,recovery,sync,analytics`
Check: `php artisan queue:failed` for failed jobs.

---

**Problem: Abandon recovery email not sent**
Checklist:
1. Lead status must be `new` at time of dispatch (check `SELECT status FROM ai_leads WHERE session_id = '...'`)
2. `cart_snapshot_json` must have `item_count > 0`
3. Recovery queue worker must be running
4. SMTP credentials must be set: `MAIL_*` env vars
5. Check `SendAbandonRecoveryEmailJob` in failed jobs table

---

**Problem: Knowledge sync job fails with Shopify 403**
Cause: Access token missing `read_content` scope.
Fix: Re-install Shopify app with required scopes: `read_content`, `read_online_store_pages`.

---

**Problem: SummariseKnowledgeItemJob keeps failing**
Cause: OpenAI quota exceeded or invalid JSON response.
Fix: Check `OPENAI_API_KEY` quota. The job has a truncation fallback — if both OpenAI and fallback fail, check `storage/logs/ai-*.log` for the exact error.

---

## Rate Limiting

**Problem: API returns 429 Too Many Requests**
Cause: Client exceeded one of the rate limiters.
Response body will include `"error_code"` in `meta`. Map:
- `ai-chat` → 20/min/session (slow down message frequency)
- `ai-lead-capture` → 5/min/session (retry after 60s)
- `ai-triggers` → 30/min/IP (triggered by polling — cache trigger response client-side)

---

## Tests

**Problem: Tests fail with `SQLSTATE[42S02]: Table not found`**
Cause: `RefreshDatabase` runs migrations, but a migration is broken.
Fix: `php artisan migrate:fresh` to verify all migrations run cleanly before running tests.

---

**Problem: Locale test `test_locale_falls_through_to_shop_setting_override` fails intermittently**
Cause: Laravel test client injecting default `Accept-Language` header.
Fix: Explicitly set `$this->withHeaders(['Accept-Language' => ''])` in the test.

---

**Problem: Test asserts `12.0` but gets `12`**
Cause: PHP JSON encoder serialises whole-number floats as integers.
Fix: Assert `12` (int) not `12.0` (float) in `assertJsonPath`.

---

**Problem: `scopeNew` method conflict**
Cause: PHP reserves `new` — `scopeNew` fails in some PHP 8.5 builds.
Fix: Already renamed to `scopeStatusNew` on `AiLead` model. Use `AiLead::query()->statusNew()` in code.
