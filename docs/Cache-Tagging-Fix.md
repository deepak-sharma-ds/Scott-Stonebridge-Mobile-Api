# Cache Tagging Error Fix

## Problem
Multiple APIs were returning the error:
```json
{
  "success": false,
  "message": "Failed to fetch page",
  "data": {
    "error": "This cache store does not support tagging."
  }
}
```

This error occurred because the application was using `Cache::tags()` which is only supported by Redis and Memcached cache drivers. When using database or file cache drivers, this method throws a `BadMethodCallException`.

## Root Cause
The following services and clients were using `Cache::tags()` directly without fallback:
- `ProductService` - Featured products and collections caching
- `ContentService` - Pages, policies, blogs, and articles caching
- `HomeService` - Home page data caching
- `BaseShopifyClient` - GraphQL query response caching

## Solution

### 1. Created Reusable Trait
Created `app/Traits/CacheWithFallback.php` with two methods:

**`cacheWithFallback()`** - Cache with automatic fallback
```php
protected function cacheWithFallback(string $key, int $ttl, callable $callback, array $tags = [])
{
    try {
        // Try to use cache with tags (Redis, Memcached)
        if (!empty($tags)) {
            return Cache::tags($tags)->remember($key, $ttl, $callback);
        }
        return Cache::remember($key, $ttl, $callback);
    } catch (\BadMethodCallException $e) {
        // Fallback to simple cache without tags (Database, File)
        return Cache::remember($key, $ttl, $callback);
    }
}
```

**`forgetCacheWithFallback()`** - Forget cache with fallback
```php
protected function forgetCacheWithFallback($keyOrTags): bool
{
    try {
        if (is_array($keyOrTags)) {
            return Cache::tags($keyOrTags)->flush();
        }
        return Cache::forget($keyOrTags);
    } catch (\BadMethodCallException $e) {
        if (is_string($keyOrTags)) {
            return Cache::forget($keyOrTags);
        }
        return false;
    }
}
```

### 2. Updated Services

#### ProductService
- Added `use CacheWithFallback;` trait
- Updated `getFeaturedProducts()` to use `cacheWithFallback()`
- Updated `getCollections()` to use `cacheWithFallback()`

#### ContentService
- Added `use CacheWithFallback;` trait
- Updated `getPageByHandle()` to use `cacheWithFallback()`
- Updated `getPolicyByType()` to use `cacheWithFallback()`
- Updated `getBlogs()` to use `cacheWithFallback()`
- Updated `getArticles()` to use `cacheWithFallback()`
- Updated `getArticle()` to use `cacheWithFallback()`

#### HomeService
- Added `use CacheWithFallback;` trait
- Removed duplicate `cacheWithFallback()` method
- Now uses trait method for `getHomePageData()`

### 3. Updated BaseShopifyClient

Added try-catch blocks for cache operations:

**Cache Read:**
```php
try {
    $cached = !empty($this->cacheTags) 
        ? Cache::tags($this->cacheTags)->get($cacheKey)
        : Cache::get($cacheKey);
} catch (\BadMethodCallException $e) {
    $cached = Cache::get($cacheKey);
}
```

**Cache Write:**
```php
try {
    if (!empty($this->cacheTags)) {
        Cache::tags($this->cacheTags)->put($cacheKey, $response, $this->cacheTtl);
    } else {
        Cache::put($cacheKey, $response, $this->cacheTtl);
    }
} catch (\BadMethodCallException $e) {
    Cache::put($cacheKey, $response, $this->cacheTtl);
}
```

## Benefits

1. **Universal Compatibility** - Works with all Laravel cache drivers:
   - Redis (with tags)
   - Memcached (with tags)
   - Database (without tags)
   - File (without tags)
   - Array (without tags)

2. **Graceful Degradation** - Automatically falls back to simple caching when tags aren't supported

3. **No Configuration Changes** - Works with existing `.env` cache configuration

4. **Performance Optimization** - Still uses tags when available for better cache invalidation

5. **Consistent Behavior** - All services now handle caching the same way

## Files Modified

1. `app/Traits/CacheWithFallback.php` (created)
2. `app/Services/Shopify/ProductService.php`
3. `app/Services/Shopify/ContentService.php`
4. `app/Services/Shopify/HomeService.php`
5. `app/Clients/Base/BaseShopifyClient.php`

## Testing

All affected endpoints now work with database cache driver:

### Content Endpoints
- ✅ `GET /api/v1/pages/{handle}`
- ✅ `GET /api/v1/policies/{type}`
- ✅ `GET /api/v1/blogs`
- ✅ `GET /api/v1/blogs/{blogHandle}/articles`
- ✅ `GET /api/v1/blogs/{blogHandle}/articles/{articleHandle}`

### Product Endpoints
- ✅ `GET /api/v1/products/featured`
- ✅ `GET /api/v1/collections`
- ✅ `GET /api/v1/collections/{handle}/products`

### Home Endpoint
- ✅ `GET /api/v1/home`

## Cache Configuration

Current configuration in `.env`:
```env
CACHE_DRIVER=database
```

To enable cache tagging (recommended for production):
```env
CACHE_DRIVER=redis
```

## Notes

- The `ResponseCacheMiddleware` already had proper tag support checking
- All `Cache::tags()` usage in the application now has proper fallback handling
- No breaking changes - existing functionality preserved
