# Configuration Guide

## Overview

This guide covers all configuration options for the Laravel Shopify Middleware API. The refactored architecture introduces centralized configuration management for better maintainability and environment-specific customization.

---

## Environment Variables

### Required Variables

These variables must be set in your `.env` file:

```env
# Application
APP_NAME="Laravel Shopify Middleware"
APP_ENV=production
APP_KEY=base64:...
APP_DEBUG=false
APP_URL=https://api.yourdomain.com

# Shopify Configuration
SHOPIFY_STORE_DOMAIN=your-store.myshopify.com
SHOPIFY_ADMIN_ACCESS_TOKEN=shpat_...
SHOPIFY_STOREFRONT_ACCESS_TOKEN=...
SHOPIFY_API_VERSION=2024-01

# Database (for webhooks and app data only)
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=laravel
DB_USERNAME=root
DB_PASSWORD=

# Cache Configuration
CACHE_DRIVER=redis
CACHE_PREFIX=shopify_api

# Redis Configuration
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=null
REDIS_PORT=6379
REDIS_DB=0

# Logging
LOG_CHANNEL=stack
LOG_LEVEL=info
LOG_DEPRECATIONS_CHANNEL=null
LOG_SLACK_WEBHOOK_URL=
```

### Optional Variables

```env
# Rate Limiting
RATE_LIMIT_PER_MINUTE=60

# Shopify Client Configuration
SHOPIFY_TIMEOUT=30
SHOPIFY_CONNECT_TIMEOUT=10
SHOPIFY_MAX_RETRIES=3
SHOPIFY_RETRY_DELAY_MS=100

# Circuit Breaker Configuration
CIRCUIT_BREAKER_FAILURE_THRESHOLD=5
CIRCUIT_BREAKER_SUCCESS_THRESHOLD=2
CIRCUIT_BREAKER_TIMEOUT_SECONDS=60

# Cache TTL (in seconds)
CACHE_TTL_PRODUCTS=900
CACHE_TTL_COLLECTIONS=1800
CACHE_TTL_CURRENCIES=86400
CACHE_TTL_CART=3600

# Currency Configuration
DEFAULT_CURRENCY=GBP
SUPPORTED_CURRENCIES=GBP,USD,EUR

# Performance
HTTP_CONNECTION_POOL_SIZE=10
```

---

## Configuration Files

### config/shopify.php

Main Shopify configuration file:

```php
<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Shopify Store Configuration
    |--------------------------------------------------------------------------
    */
    'store' => [
        'domain' => env('SHOPIFY_STORE_DOMAIN'),
        'api_version' => env('SHOPIFY_API_VERSION', '2024-01'),
    ],

    /*
    |--------------------------------------------------------------------------
    | API Access Tokens
    |--------------------------------------------------------------------------
    */
    'credentials' => [
        'admin_access_token' => env('SHOPIFY_ADMIN_ACCESS_TOKEN'),
        'storefront_access_token' => env('SHOPIFY_STOREFRONT_ACCESS_TOKEN'),
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP Client Configuration
    |--------------------------------------------------------------------------
    */
    'http' => [
        'timeout' => env('SHOPIFY_TIMEOUT', 30),
        'connect_timeout' => env('SHOPIFY_CONNECT_TIMEOUT', 10),
        'pool_size' => env('HTTP_CONNECTION_POOL_SIZE', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Retry Policy Configuration
    |--------------------------------------------------------------------------
    */
    'retry' => [
        'max_attempts' => env('SHOPIFY_MAX_RETRIES', 3),
        'initial_delay_ms' => env('SHOPIFY_RETRY_DELAY_MS', 100),
        'max_delay_ms' => 5000,
        'multiplier' => 2.0,
        'jitter' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Circuit Breaker Configuration
    |--------------------------------------------------------------------------
    */
    'circuit_breaker' => [
        'failure_threshold' => env('CIRCUIT_BREAKER_FAILURE_THRESHOLD', 5),
        'success_threshold' => env('CIRCUIT_BREAKER_SUCCESS_THRESHOLD', 2),
        'timeout_seconds' => env('CIRCUIT_BREAKER_TIMEOUT_SECONDS', 60),
        'window_seconds' => 120,
    ],

    /*
    |--------------------------------------------------------------------------
    | Cache Configuration
    |--------------------------------------------------------------------------
    */
    'cache' => [
        'enabled' => env('SHOPIFY_CACHE_ENABLED', true),
        'ttl' => [
            'products' => env('CACHE_TTL_PRODUCTS', 900), // 15 minutes
            'collections' => env('CACHE_TTL_COLLECTIONS', 1800), // 30 minutes
            'currencies' => env('CACHE_TTL_CURRENCIES', 86400), // 24 hours
            'cart' => env('CACHE_TTL_CART', 3600), // 1 hour
        ],
        'tags' => [
            'enabled' => true,
            'prefix' => 'shopify',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Currency Configuration
    |--------------------------------------------------------------------------
    */
    'currency' => [
        'default' => env('DEFAULT_CURRENCY', 'GBP'),
        'supported' => explode(',', env('SUPPORTED_CURRENCIES', 'GBP,USD,EUR')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate Limiting Configuration
    |--------------------------------------------------------------------------
    */
    'rate_limit' => [
        'per_minute' => env('RATE_LIMIT_PER_MINUTE', 60),
        'by_ip' => true,
        'by_user' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | GraphQL Configuration
    |--------------------------------------------------------------------------
    */
    'graphql' => [
        'admin_path' => app_path('GraphQL/admin'),
        'storefront_path' => app_path('GraphQL/storefront'),
        'cache_queries' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Logging Configuration
    |--------------------------------------------------------------------------
    */
    'logging' => [
        'enabled' => true,
        'channels' => [
            'shopify' => 'shopify',
            'api' => 'api',
            'performance' => 'performance',
            'error' => 'error',
        ],
        'log_requests' => env('LOG_SHOPIFY_REQUESTS', true),
        'log_responses' => env('LOG_SHOPIFY_RESPONSES', false),
        'log_performance' => env('LOG_PERFORMANCE', true),
    ],
];
```

---

### config/logging.php

Enhanced logging configuration:

```php
<?php

use App\Logging\CorrelationIdProcessor;
use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogUdpHandler;
use Monolog\Processor\PsrLogMessageProcessor;

return [
    'default' => env('LOG_CHANNEL', 'stack'),

    'deprecations' => [
        'channel' => env('LOG_DEPRECATIONS_CHANNEL', 'null'),
        'trace' => false,
    ],

    'channels' => [
        'stack' => [
            'driver' => 'stack',
            'channels' => ['single', 'shopify', 'api', 'performance'],
            'ignore_exceptions' => false,
        ],

        'single' => [
            'driver' => 'single',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
        ],

        // Shopify API requests and responses
        'shopify' => [
            'driver' => 'daily',
            'path' => storage_path('logs/shopify.log'),
            'level' => env('LOG_LEVEL', 'info'),
            'days' => 14,
            'replace_placeholders' => true,
            'tap' => [CorrelationIdProcessor::class],
        ],

        // API endpoint requests
        'api' => [
            'driver' => 'daily',
            'path' => storage_path('logs/api.log'),
            'level' => env('LOG_LEVEL', 'info'),
            'days' => 14,
            'replace_placeholders' => true,
            'tap' => [CorrelationIdProcessor::class],
        ],

        // Performance metrics
        'performance' => [
            'driver' => 'daily',
            'path' => storage_path('logs/performance.log'),
            'level' => 'info',
            'days' => 7,
            'replace_placeholders' => true,
            'tap' => [CorrelationIdProcessor::class],
        ],

        // Error logging
        'error' => [
            'driver' => 'daily',
            'path' => storage_path('logs/error.log'),
            'level' => 'error',
            'days' => 30,
            'replace_placeholders' => true,
            'tap' => [CorrelationIdProcessor::class],
        ],

        'daily' => [
            'driver' => 'daily',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => 14,
            'replace_placeholders' => true,
        ],

        'slack' => [
            'driver' => 'slack',
            'url' => env('LOG_SLACK_WEBHOOK_URL'),
            'username' => 'Laravel Log',
            'emoji' => ':boom:',
            'level' => env('LOG_LEVEL', 'critical'),
            'replace_placeholders' => true,
        ],

        'null' => [
            'driver' => 'monolog',
            'handler' => NullHandler::class,
        ],
    ],
];
```

---

### config/cache.php

Cache configuration with Redis support:

```php
<?php

return [
    'default' => env('CACHE_DRIVER', 'redis'),

    'stores' => [
        'redis' => [
            'driver' => 'redis',
            'connection' => 'cache',
            'lock_connection' => 'default',
        ],

        'file' => [
            'driver' => 'file',
            'path' => storage_path('framework/cache/data'),
            'lock_path' => storage_path('framework/cache/data'),
        ],

        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],
    ],

    'prefix' => env('CACHE_PREFIX', 'shopify_api'),
];
```

---

## Service Provider Configuration

### app/Providers/AppServiceProvider.php

Service bindings and configuration validation:

```php
<?php

namespace App\Providers;

use App\Clients\Shopify\AdminApiClient;
use App\Clients\Shopify\StorefrontApiClient;
use App\Contracts\Cache\CacheStrategyInterface;
use App\Contracts\Services\AuthServiceInterface;
use App\Contracts\Services\CartServiceInterface;
use App\Contracts\Services\CustomerServiceInterface;
use App\Contracts\Services\OrderServiceInterface;
use App\Contracts\Services\ProductServiceInterface;
use App\Contracts\Shopify\AdminApiClientInterface;
use App\Contracts\Shopify\StorefrontApiClientInterface;
use App\Services\Cache\ShopifyCacheStrategy;
use App\Services\Shopify\AuthService;
use App\Services\Shopify\CartService;
use App\Services\Shopify\CustomerService;
use App\Services\Shopify\OrderService;
use App\Services\Shopify\ProductService;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Bind Shopify clients
        $this->app->singleton(AdminApiClientInterface::class, AdminApiClient::class);
        $this->app->singleton(StorefrontApiClientInterface::class, StorefrontApiClient::class);

        // Bind services
        $this->app->singleton(ProductServiceInterface::class, ProductService::class);
        $this->app->singleton(CartServiceInterface::class, CartService::class);
        $this->app->singleton(OrderServiceInterface::class, OrderService::class);
        $this->app->singleton(CustomerServiceInterface::class, CustomerService::class);
        $this->app->singleton(AuthServiceInterface::class, AuthService::class);

        // Bind cache strategy
        $this->app->singleton(CacheStrategyInterface::class, ShopifyCacheStrategy::class);
    }

    public function boot(): void
    {
        // Validate required configuration
        $this->validateShopifyConfiguration();
    }

    protected function validateShopifyConfiguration(): void
    {
        $required = [
            'shopify.store.domain',
            'shopify.credentials.admin_access_token',
            'shopify.credentials.storefront_access_token',
        ];

        foreach ($required as $key) {
            if (empty(config($key))) {
                throw new \RuntimeException("Required configuration [{$key}] is not set");
            }
        }
    }
}
```

---

## Middleware Configuration

### bootstrap/app.php

Middleware registration:

```php
<?php

use App\Http\Middleware\ApiLoggingMiddleware;
use App\Http\Middleware\CorrelationIdMiddleware;
use App\Http\Middleware\CurrencyMiddleware;
use App\Http\Middleware\RateLimitMiddleware;
use App\Http\Middleware\ResponseCacheMiddleware;
use App\Http\Middleware\ShopifyAuthMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Global middleware
        $middleware->append(CorrelationIdMiddleware::class);

        // API middleware groups
        $middleware->group('api.v1', [
            CorrelationIdMiddleware::class,
            CurrencyMiddleware::class,
            RateLimitMiddleware::class,
            ApiLoggingMiddleware::class,
            ResponseCacheMiddleware::class,
        ]);

        // Alias middleware
        $middleware->alias([
            'shopify.auth' => ShopifyAuthMiddleware::class,
            'currency' => CurrencyMiddleware::class,
            'rate.limit' => RateLimitMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
```

---

## Environment-Specific Configuration

### Development Environment

```env
APP_ENV=local
APP_DEBUG=true
LOG_LEVEL=debug

# Use file cache for development
CACHE_DRIVER=file

# Disable rate limiting
RATE_LIMIT_PER_MINUTE=1000

# Enable verbose logging
LOG_SHOPIFY_REQUESTS=true
LOG_SHOPIFY_RESPONSES=true
LOG_PERFORMANCE=true

# Lower cache TTLs for testing
CACHE_TTL_PRODUCTS=60
CACHE_TTL_COLLECTIONS=120
```

### Staging Environment

```env
APP_ENV=staging
APP_DEBUG=false
LOG_LEVEL=info

# Use Redis cache
CACHE_DRIVER=redis

# Standard rate limiting
RATE_LIMIT_PER_MINUTE=60

# Moderate logging
LOG_SHOPIFY_REQUESTS=true
LOG_SHOPIFY_RESPONSES=false
LOG_PERFORMANCE=true

# Standard cache TTLs
CACHE_TTL_PRODUCTS=900
CACHE_TTL_COLLECTIONS=1800
```

### Production Environment

```env
APP_ENV=production
APP_DEBUG=false
LOG_LEVEL=warning

# Use Redis cache
CACHE_DRIVER=redis

# Strict rate limiting
RATE_LIMIT_PER_MINUTE=60

# Minimal logging
LOG_SHOPIFY_REQUESTS=false
LOG_SHOPIFY_RESPONSES=false
LOG_PERFORMANCE=true

# Optimized cache TTLs
CACHE_TTL_PRODUCTS=900
CACHE_TTL_COLLECTIONS=1800
CACHE_TTL_CURRENCIES=86400
```

---

## Performance Tuning

### Cache Optimization

```php
// config/shopify.php
'cache' => [
    'enabled' => true,
    'ttl' => [
        // Frequently accessed, rarely changed
        'products' => 900, // 15 minutes
        'collections' => 1800, // 30 minutes
        'currencies' => 86400, // 24 hours
        
        // User-specific, moderate TTL
        'cart' => 3600, // 1 hour
        
        // Never cache mutations
        'mutations' => 0,
    ],
],
```

### Connection Pooling

```php
// config/shopify.php
'http' => [
    'timeout' => 30,
    'connect_timeout' => 10,
    'pool_size' => 10, // Adjust based on traffic
],
```

### Retry Configuration

```php
// config/shopify.php
'retry' => [
    'max_attempts' => 3,
    'initial_delay_ms' => 100,
    'max_delay_ms' => 5000,
    'multiplier' => 2.0, // Exponential backoff
    'jitter' => true, // Add randomness to prevent thundering herd
],
```

### Circuit Breaker

```php
// config/shopify.php
'circuit_breaker' => [
    'failure_threshold' => 5, // Open after 5 failures
    'success_threshold' => 2, // Close after 2 successes
    'timeout_seconds' => 60, // Stay open for 60 seconds
    'window_seconds' => 120, // Count failures in 2-minute window
],
```

---

## Security Configuration

### API Rate Limiting

```php
// config/shopify.php
'rate_limit' => [
    'per_minute' => 60,
    'by_ip' => true, // Rate limit by IP address
    'by_user' => false, // Don't rate limit by user (guest-friendly)
],
```

### CORS Configuration

```php
// config/cors.php
return [
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => [
        'https://yourmobileapp.com',
        'capacitor://localhost',
        'ionic://localhost',
    ],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => ['X-Correlation-ID', 'X-RateLimit-Limit', 'X-RateLimit-Remaining'],
    'max_age' => 0,
    'supports_credentials' => true,
];
```

---

## Monitoring Configuration

### Log Rotation

```bash
# /etc/logrotate.d/laravel
/path/to/storage/logs/*.log {
    daily
    missingok
    rotate 14
    compress
    delaycompress
    notifempty
    create 0640 www-data www-data
    sharedscripts
}
```

### Health Checks

```php
// routes/web.php
Route::get('/health', function () {
    return response()->json([
        'status' => 'healthy',
        'timestamp' => now()->toIso8601String(),
        'services' => [
            'cache' => Cache::has('health_check'),
            'database' => DB::connection()->getPdo() !== null,
        ],
    ]);
});
```

---

## Troubleshooting

### Common Issues

**Issue: Configuration not loading**
```bash
# Clear configuration cache
php artisan config:clear
php artisan config:cache
```

**Issue: Cache not working**
```bash
# Clear cache
php artisan cache:clear

# Verify Redis connection
php artisan tinker
>>> Cache::put('test', 'value', 60);
>>> Cache::get('test');
```

**Issue: Rate limiting too strict**
```env
# Increase rate limit temporarily
RATE_LIMIT_PER_MINUTE=120
```

**Issue: Slow API responses**
```env
# Increase cache TTLs
CACHE_TTL_PRODUCTS=1800
CACHE_TTL_COLLECTIONS=3600

# Increase connection pool
HTTP_CONNECTION_POOL_SIZE=20
```

---

## Configuration Checklist

Before deploying:

- [ ] Set all required environment variables
- [ ] Configure Shopify credentials
- [ ] Set up Redis for caching
- [ ] Configure logging channels
- [ ] Set appropriate cache TTLs
- [ ] Configure rate limiting
- [ ] Set up CORS for mobile app
- [ ] Configure circuit breaker thresholds
- [ ] Set up log rotation
- [ ] Configure health check endpoints
- [ ] Test configuration in staging
- [ ] Document custom configuration changes

---

## Additional Resources

- **Laravel Configuration**: https://laravel.com/docs/configuration
- **Redis Configuration**: https://redis.io/docs/manual/config/
- **Shopify API**: https://shopify.dev/docs/api
- **Monolog Logging**: https://github.com/Seldaek/monolog
