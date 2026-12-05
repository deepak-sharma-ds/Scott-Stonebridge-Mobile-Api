# Production Deployment Guide

---

## Prerequisites

| Software | Version | Notes |
|---|---|---|
| Linux server | Ubuntu 22.04 LTS recommended | Min 2 vCPU / 4 GB RAM |
| PHP | 8.5 (php-fpm) | Extensions: `phpredis` or `predis`, `curl`, `mbstring`, `json`, `pdo`, `pdo_mysql`, `opcache` |
| Nginx or Apache | latest stable | |
| MySQL | 8.0+ | |
| Redis | 7.0+ | Managed service recommended: Redis Cloud, Upstash, AWS ElastiCache |
| Supervisor | latest stable | For queue workers |
| Git | any | |
| Composer | 2.x | |
| SSL certificate | | Let's Encrypt / ACM |

---

## Pre-Deploy Checklist

Before deploying, verify locally:

- [ ] All tests pass: `php artisan test --compact --filter='AI|Sales'`
- [ ] Pint clean: `vendor/bin/pint --dirty --format agent`
- [ ] `.env.example` has all required keys
- [ ] No secrets committed to git
- [ ] Migrations are non-destructive (no DROP COLUMN without backup)
- [ ] Queue worker supervisord config updated for new queues

---

## Server Setup

### Step 1 — Install Dependencies

```bash
# PHP 8.5 + extensions
sudo apt update
sudo apt install -y php8.5-fpm php8.5-cli php8.5-mysql php8.5-redis php8.5-curl \
    php8.5-mbstring php8.5-xml php8.5-zip php8.5-intl php8.5-opcache

# Composer
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer

# Nginx
sudo apt install -y nginx

# Supervisor
sudo apt install -y supervisor

# Redis (if self-hosted; prefer managed)
sudo apt install -y redis-server
sudo systemctl enable redis-server
```

### Step 2 — Nginx Configuration

`/etc/nginx/sites-available/scott-stonebridge-api`:

```nginx
server {
    listen 443 ssl http2;
    server_name api.yourstore.com;

    root /var/www/scott-stonebridge-api/public;
    index index.php;

    ssl_certificate /etc/letsencrypt/live/api.yourstore.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/api.yourstore.com/privkey.pem;

    # SSE streaming — disable buffering for /chat/stream
    location ~* /api/v1/ai/chat/stream {
        fastcgi_pass unix:/var/run/php/php8.5-fpm.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_buffering off;
        fastcgi_read_timeout 120;
    }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/var/run/php/php8.5-fpm.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_read_timeout 60;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}

# Redirect HTTP to HTTPS
server {
    listen 80;
    server_name api.yourstore.com;
    return 301 https://$host$request_uri;
}
```

```bash
sudo ln -s /etc/nginx/sites-available/scott-stonebridge-api /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

### Step 3 — Application Setup

```bash
cd /var/www
sudo git clone {repo-url} scott-stonebridge-api
cd scott-stonebridge-api

# Set permissions
sudo chown -R www-data:www-data /var/www/scott-stonebridge-api
sudo chmod -R 755 /var/www/scott-stonebridge-api
sudo chmod -R 775 /var/www/scott-stonebridge-api/storage
sudo chmod -R 775 /var/www/scott-stonebridge-api/bootstrap/cache

# Install dependencies (no dev)
composer install --no-dev --optimize-autoloader --no-interaction
```

### Step 4 — Environment Configuration

```bash
cp .env.example .env
php artisan key:generate
```

Fill in production `.env`:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://api.yourstore.com

LOG_CHANNEL=stack
LOG_DEPRECATIONS_CHANNEL=null
LOG_LEVEL=error

DB_CONNECTION=mysql
DB_HOST=your-rds-endpoint.amazonaws.com
DB_PORT=3306
DB_DATABASE=scott_stonebridge_prod
DB_USERNAME=prod_user
DB_PASSWORD=strong-password-here

CACHE_DRIVER=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=redis

REDIS_CLIENT=phpredis
REDIS_HOST=your-redis-endpoint.upstash.io
REDIS_PORT=6379
REDIS_PASSWORD=your-redis-password

OPENAI_API_KEY=sk-prod-your-key
OPENAI_MODEL=gpt-4.1-mini

SHOPIFY_STORE_DOMAIN=yourstore.myshopify.com
SHOPIFY_ACCESS_TOKEN=your-prod-access-token
SHOPIFY_STOREFRONT_ACCESS_TOKEN=your-prod-storefront-token

CHATBOT_ENABLED=true
CHATBOT_ESCALATION_EMAIL=support@yourcompany.com
CHATBOT_DEFAULT_FREE_SHIP_THRESHOLD=50.00
CHATBOT_FALLBACK_LOCALE=en
KNOWLEDGE_SYNC_HOUR=2
```

### Step 5 — Run Migrations

```bash
# Always backup before migrating in production
mysqldump -u root scott_stonebridge_prod > /tmp/pre-deploy-backup.sql

php artisan migrate --force
php artisan migrate:status
```

### Step 6 — Cache Optimisation

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
```

**Important:** After any `.env` or config change, re-run `php artisan config:cache`. After any route change, re-run `php artisan route:cache`.

### Step 7 — Set Up Supervisor

Copy the supervisord config from `docs/ai-chatbot/queue-setup.md` — Supervisor section.

Place it at `/etc/supervisor/conf.d/laravel-queues.conf`, updating the `command` path to `/var/www/scott-stonebridge-api/artisan`.

```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl start all
sudo supervisorctl status
```

### Step 8 — Set Up Cron (Laravel Scheduler)

```bash
# Add to www-data crontab
sudo crontab -u www-data -e
```

Add:

```cron
* * * * * cd /var/www/scott-stonebridge-api && php artisan schedule:run >> /dev/null 2>&1
```

This runs the Laravel scheduler every minute. The scheduler then fires `SyncStoreKnowledgeJob` at `KNOWLEDGE_SYNC_HOUR` daily.

### Step 9 — Production Smoke Tests

```bash
# Health check
curl -s https://api.yourstore.com/api/v1/ai/chat/start \
  -X POST -H "Content-Type: application/json" \
  -d '{"shop_domain":"yourstore.myshopify.com"}' | jq '.success'
# Expected: true

# Verify queue workers running
sudo supervisorctl status

# Verify scheduler registered
php artisan schedule:list
```

---

## Deployment (Subsequent Releases)

Zero-downtime deploy script:

```bash
#!/bin/bash
set -e

DEPLOY_DIR=/var/www/scott-stonebridge-api

cd $DEPLOY_DIR

# 1. Pull latest
git pull origin main

# 2. Install dependencies
composer install --no-dev --optimize-autoloader --no-interaction

# 3. Run migrations (non-destructive only)
php artisan migrate --force

# 4. Rebuild caches
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache

# 5. Restart queue workers gracefully
php artisan queue:restart

# 6. Reload PHP-FPM
sudo systemctl reload php8.5-fpm

echo "Deploy complete."
```

**Note:** `php artisan queue:restart` signals workers to finish their current job then restart cleanly. Workers must be managed by Supervisor so they restart automatically.

---

## Monitoring & Alerting

### Log Channels

- `ai` channel — `storage/logs/ai-YYYY-MM-DD.log` — all intent, locale, safety events
- `stack` channel — `storage/logs/laravel.log` — application errors

Recommended: ship logs to Papertrail, Datadog, or CloudWatch.

### Key Metrics to Monitor

- Redis queue depths: `LLEN queues:ai`, `LLEN queues:recovery`, `LLEN queues:sync`
- Failed jobs: `php artisan queue:failed` (set alert if > 0)
- `ai_conversations` growth rate
- `conversion_events` order_placed count (revenue attribution)
- OpenAI API error rate (check ai log for "OpenAI" warnings)

### Rollback

```bash
# Roll back last migration (only if non-destructive)
php artisan migrate:rollback

# Revert code
git checkout HEAD~1
composer install --no-dev --optimize-autoloader
php artisan config:cache
php artisan route:cache
php artisan queue:restart
sudo systemctl reload php8.5-fpm
```
