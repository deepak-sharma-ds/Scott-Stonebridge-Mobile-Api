# Queue Setup & Worker Guide

## Overview

The AI system uses Redis queues. Five dedicated queues separate concerns and allow independent scaling:

| Queue | Purpose | Jobs |
|---|---|---|
| `ai` | Core chatbot background work | GenerateConversationSummaryJob, StoreAnalyticsJob, NotifyEscalationJob |
| `sales` | Sales event placeholder | (Phase A event stubs) |
| `recovery` | Abandon recovery emails | SendAbandonRecoveryEmailJob |
| `sync` | Knowledge sync + summarisation | SyncStoreKnowledgeJob, SummariseKnowledgeItemJob |
| `analytics` | Conversion funnel events | StoreConversionEventJob |

## Prerequisites

- Redis server running (default: `127.0.0.1:6379`)
- `.env` `QUEUE_CONNECTION=redis` or `CHATBOT_SALES_QUEUE_CONNECTION=redis`
- `REDIS_CLIENT=phpredis` (or `predis` if phpredis ext not installed)

## Starting Workers

### Development (single process, all queues)

```bash
php artisan queue:work redis --queue=ai,sales,recovery,sync,analytics
```

### Development (separate processes for better observability)

```bash
# Terminal 1 - core AI
php artisan queue:work redis --queue=ai --tries=3

# Terminal 2 - abandon recovery
php artisan queue:work redis --queue=recovery --tries=3

# Terminal 3 - knowledge sync (slow jobs, higher timeout)
php artisan queue:work redis --queue=sync --timeout=180 --tries=3

# Terminal 4 - conversion analytics
php artisan queue:work redis --queue=analytics --tries=3
```

## Job Details

### SendAbandonRecoveryEmailJob

```
queue:    recovery
$tries:   3
$timeout: 30
$backoff: [60, 300, 900]  # 1min, 5min, 15min
```

Idempotent: re-checks lead status before sending. Won't send twice on duplicate dispatch.

### SyncStoreKnowledgeJob

```
queue:    sync
$tries:   3
$timeout: 120
$backoff: [300, 600, 1200]  # 5min, 10min, 20min
```

Paginates Shopify Admin API for pages, policies, and blog articles. Dispatches one `SummariseKnowledgeItemJob` per item.

### SummariseKnowledgeItemJob

```
queue:    sync
$tries:   3
$timeout: 60
```

Calls `gpt-4.1-mini` in JSON mode to produce a ≤300-token summary. Falls back to truncated raw content if OpenAI fails.

### StoreConversionEventJob

```
queue:    analytics
$tries:   3
$timeout: 30
```

Inserts into `conversion_events`. On `order_placed`: updates `ai_conversations.revenue_attributed` and `conversion_type`.

### GenerateConversationSummaryJob

```
queue:    ai
$tries:   3
$timeout: 60
```

Calls OpenAI to summarise the full conversation on session end.

## Scheduling (Daily Knowledge Sync)

The knowledge sync is scheduled in `routes/console.php`:

```php
Schedule::call(function () {
    ShopSetting::pluck('shop_domain')
        ->each(fn ($shop) => SyncStoreKnowledgeJob::dispatch($shop)
            ->onConnection(config('sales.queue.connection'))
            ->onQueue(config('sales.queue.sync'))
        );
})->dailyAt(sprintf('%02d:00', config('sales.knowledge.sync_hour', 2)))
  ->name('ai-knowledge-sync')
  ->withoutOverlapping();
```

This runs at `KNOWLEDGE_SYNC_HOUR` (default 2:00am) for every shop in `shop_settings`.

## First-Run Sync

On `POST /api/v1/ai/chat/start`, if no `store_knowledge` rows exist for the shop, `SyncStoreKnowledgeJob` is dispatched immediately (fire-and-forget). Subsequent calls skip the dispatch.

## Production Process Manager (Supervisor)

Example `/etc/supervisor/conf.d/laravel-queues.conf`:

```ini
[program:laravel-ai]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/html/artisan queue:work redis --queue=ai --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
numprocs=2
redirect_stderr=true
stdout_logfile=/var/log/supervisor/laravel-ai.log

[program:laravel-recovery]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/html/artisan queue:work redis --queue=recovery --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
user=www-data
numprocs=1
redirect_stderr=true
stdout_logfile=/var/log/supervisor/laravel-recovery.log

[program:laravel-sync]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/html/artisan queue:work redis --queue=sync --sleep=3 --tries=3 --timeout=180 --max-time=3600
autostart=true
autorestart=true
user=www-data
numprocs=1
redirect_stderr=true
stdout_logfile=/var/log/supervisor/laravel-sync.log

[program:laravel-analytics]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/html/artisan queue:work redis --queue=analytics --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
user=www-data
numprocs=1
redirect_stderr=true
stdout_logfile=/var/log/supervisor/laravel-analytics.log
```

Apply: `supervisorctl reread && supervisorctl update && supervisorctl start all`

## Monitoring Failed Jobs

```bash
# View failed jobs
php artisan queue:failed

# Retry a specific failed job
php artisan queue:retry {id}

# Retry all failed jobs
php artisan queue:retry all

# Clear all failed jobs
php artisan queue:flush
```

## Redis Keys to Monitor

```bash
# View queue depths (Redis CLI)
LLEN queues:ai
LLEN queues:recovery
LLEN queues:sync
LLEN queues:analytics

# View failed jobs table
php artisan queue:failed
```
