# Development Server Setup

Complete guide to setting up the Scott Stonebridge Mobile API locally (Windows + Laragon or Linux), running all AI chatbot features including queues and Redis.

---

## Prerequisites

| Software | Version | Notes |
|---|---|---|
| PHP | 8.5 | Extensions: `ext-redis` (phpredis) or `predis/predis`, `ext-curl`, `ext-mbstring`, `ext-json`, `ext-pdo`, `ext-pdo_mysql` |
| Composer | 2.x | |
| Node.js | 18+ | Includes npm |
| MySQL | 8.0+ | Laragon bundles this |
| Redis | 7.0+ | Laragon includes Redis via separate add-on, or use WSL2 + `sudo apt install redis-server` |
| Git | any | |

---

## Step 1 — Clone & Install Dependencies

```bash
git clone {repo-url} Scott-Stonebridge-Mobile-Api
cd Scott-Stonebridge-Mobile-Api
composer install
npm install
```

---

## Step 2 — Environment Setup

```bash
cp .env.example .env
php artisan key:generate
```

Open `.env` and fill in:

```dotenv
APP_NAME="Scott Stonebridge Mobile API"
APP_ENV=local
APP_DEBUG=true
APP_URL=http://scott-stonebridge-mobile-api.test   # or your Laragon domain

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=scott_stonebridge_api
DB_USERNAME=root
DB_PASSWORD=

QUEUE_CONNECTION=redis
REDIS_CLIENT=phpredis        # or predis if phpredis not installed
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=null

# OpenAI
OPENAI_API_KEY=sk-your-openai-key
OPENAI_MODEL=gpt-4.1-mini
OPENAI_COMPLEX_MODEL=gpt-4.1

# Shopify
SHOPIFY_API_KEY=your-api-key
SHOPIFY_API_SECRET=your-api-secret
SHOPIFY_STORE_DOMAIN=yourstore.myshopify.com
SHOPIFY_ACCESS_TOKEN=your-access-token
SHOPIFY_API_VERSION=2024-10
SHOPIFY_STOREFRONT_ACCESS_TOKEN=your-storefront-token

# AI Chatbot (Phase 1)
CHATBOT_ENABLED=true
CHATBOT_ESCALATION_EMAIL=dev@yourcompany.com

# AI Sales Agent (Phase 2)
CHATBOT_DEFAULT_FREE_SHIP_THRESHOLD=50.00
CHATBOT_FALLBACK_LOCALE=en
KNOWLEDGE_SYNC_HOUR=2
```

---

## Step 3 — Database Setup

```bash
# Create the database first (via MySQL Workbench, phpMyAdmin, or CLI)
mysql -u root -e "CREATE DATABASE scott_stonebridge_api CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

# Run all migrations
php artisan migrate

# Verify all tables were created
php artisan migrate:status
```

Expected tables (AI-related): `ai_conversations`, `ai_messages`, `ai_leads`, `trigger_rules`, `store_knowledge`, `conversion_events`, `shop_settings`

---

## Step 4 — Verify Redis Connection

```bash
php artisan tinker --execute 'echo Cache::store("redis")->set("test_key", "ok") ? "Redis OK" : "Redis FAILED";'
```

If Redis is not running (Windows):

```bash
# Option A: Laragon Redis (enable in Laragon panel)

# Option B: WSL2
wsl redis-server --daemonize yes

# Option C: Docker
docker run -d -p 6379:6379 redis:7-alpine
```

---

## Step 5 — Start Queue Workers

Open a separate terminal:

```bash
php artisan queue:work redis --queue=ai,sales,recovery,sync,analytics
```

For active development with auto-restart on code changes:

```bash
php artisan queue:work redis --queue=ai,sales,recovery,sync,analytics --tries=3 --sleep=1
```

---

## Step 6 — Start the Application

Laragon serves automatically. If using `artisan serve`:

```bash
php artisan serve --host=0.0.0.0 --port=8000
```

---

## Step 7 — Seed Initial Shop Settings (optional)

```bash
php artisan tinker --execute '
\App\Models\ShopSetting::factory()
    ->forShop(env("SHOPIFY_STORE_DOMAIN"))
    ->withLocaleOverride("en")
    ->withAllowedLocales(["en", "fr", "de"])
    ->create();
echo "ShopSetting seeded.";
'
```

---

## Step 8 — Trigger First Knowledge Sync

```bash
php artisan tinker --execute '
\App\Jobs\Sales\SyncStoreKnowledgeJob::dispatch(env("SHOPIFY_STORE_DOMAIN"))
    ->onConnection("redis")
    ->onQueue("sync");
echo "SyncStoreKnowledgeJob dispatched.";
'
```

Then watch the queue worker terminal — `SummariseKnowledgeItemJob` will dispatch per content item.

---

## Step 9 — Smoke Test the API

```bash
# Start session
curl -s -X POST http://localhost:8000/api/v1/ai/chat/start \
  -H "Content-Type: application/json" \
  -d '{"shop_domain":"yourstore.myshopify.com","shopify_locale":"en"}' | jq .

# Get triggers
curl -s "http://localhost:8000/api/v1/ai/triggers/yourstore.myshopify.com?page_type=cart&session_hash=test123" | jq .

# Get upsell suggestions
curl -s -X POST http://localhost:8000/api/v1/ai/upsell/suggestions \
  -H "Content-Type: application/json" \
  -d '{"session_id":"SESSION_ID_FROM_ABOVE","shop_domain":"yourstore.myshopify.com","cart_items":[{"product_id":"gid://shopify/Product/123","quantity":1}],"cart_total":32.50,"currency":"GBP"}' | jq .
```

---

## Step 10 — Run the Test Suite

```bash
# AI tests
php artisan test --compact tests/Feature/Api/V1/AI/

# Sales tests
php artisan test --compact tests/Feature/Api/V1/Sales/

# All AI + Sales tests
php artisan test --compact --filter='AI|Sales'
```

---

## Troubleshooting

**phpredis not installed:** Switch to `predis` in `.env`: `REDIS_CLIENT=predis`. Install: `composer require predis/predis`.

**Queue jobs not running:** Ensure queue worker is running. Check `php artisan queue:failed` for errors.

**OpenAI 401 error:** Verify `OPENAI_API_KEY` is set and valid.

**Shopify 401 error:** Verify `SHOPIFY_ACCESS_TOKEN` and `SHOPIFY_API_VERSION`.

**Knowledge sync fails with 0 items:** Verify Shopify Admin API scopes include `read_content` and `read_online_store_pages`.
