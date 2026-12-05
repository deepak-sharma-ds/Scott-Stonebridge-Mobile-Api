# Missing Services Resolution

## Issue
Two service classes were missing from the codebase:
1. `HomeService` - Required by `HomeController`
2. `WishlistService` - Required by `WishlistController`

This caused the application to fail with "Target class does not exist" errors.

## Resolution

### 1. HomeService Created

**Location:** `app/Services/Shopify/HomeService.php`

**Features:**
- Fetches home page data (featured products, collections, banners)
- Manages newsletter subscriptions via customer `acceptsMarketing` field
- Implements caching for improved performance
- Uses both Storefront and Admin API clients

**Key Methods:**
- `getHomePageData()` - Returns featured products and collections for home screen
- `subscribeToNewsletter()` - Updates customer to accept marketing emails
- `fetchFeaturedProducts()` - Fetches products from a featured collection
- `fetchCollections()` - Fetches store collections

**GraphQL Queries Used:**
- `storefront/products/get_featured_products.graphql`
- `storefront/collections/get_collections.graphql`
- `storefront/customer/get_customer_profile.graphql`
- `admin/customer/customer_update.graphql`

**Interface:** `App\Contracts\Services\HomeServiceInterface`

### 2. WishlistService Created

**Location:** `app/Services/Shopify/WishlistService.php`

**Features:**
- Manages customer wishlist using Shopify metafields
- Stores wishlist as JSON array in customer metafield (namespace: "wishlist", key: "items")
- Fetches full product details for wishlist items
- Prevents duplicate products in wishlist
- Validates product existence before adding

**Key Methods:**
- `getWishlist()` - Retrieves customer wishlist with full product details
- `addItem()` - Adds a product to wishlist (prevents duplicates)
- `removeItem()` - Removes a product from wishlist
- `fetchWishlistProducts()` - Enriches wishlist with product data
- `updateWishlistMetafield()` - Updates customer metafield via Admin API

**GraphQL Queries Used:**
- `storefront/wishlist/get_customer_wishlist.graphql`
- `storefront/product/get_product_details.graphql`
- `admin/wishlist/update_admin_wishlist.graphql`

**Interface:** `App\Contracts\Services\WishlistServiceInterface`

### 3. Service Provider Registration

Both services were registered in `app/Providers/AppServiceProvider.php`:

```php
$this->app->bind(
    \App\Contracts\Services\HomeServiceInterface::class,
    \App\Services\Shopify\HomeService::class
);

$this->app->bind(
    \App\Contracts\Services\WishlistServiceInterface::class,
    \App\Services\Shopify\WishlistService::class
);
```

### 4. Controller Updates

Updated controllers to use interfaces instead of concrete classes:

**HomeController:**
```php
public function __construct(
    protected HomeServiceInterface $homeService
) {}
```

**WishlistController:**
```php
public function __construct(
    protected WishlistServiceInterface $wishlistService
) {}
```

## API Endpoints

### Home Endpoints

1. **GET /api/v1/home**
   - Returns featured products, collections, and banners
   - Response: `HomeResource` with featured products and collections

2. **POST /api/v1/home/subscribe**
   - Subscribes customer to newsletter
   - Requires: `access_token`, `email`
   - Updates customer's `acceptsMarketing` field to `true`

### Wishlist Endpoints

1. **GET /api/v1/wishlist**
   - Returns customer's wishlist with full product details
   - Requires: `access_token`
   - Response: `WishlistResource` with items array

2. **POST /api/v1/wishlist/items**
   - Adds product to wishlist
   - Requires: `access_token`, `product_id`
   - Prevents duplicate products
   - Validates product exists before adding

3. **DELETE /api/v1/wishlist/items/{productId}**
   - Removes product from wishlist
   - Requires: `access_token`
   - Returns updated wishlist

## Implementation Details

### Wishlist Storage

Wishlist items are stored in Shopify customer metafields:
- **Namespace:** `wishlist`
- **Key:** `items`
- **Type:** `json`
- **Value:** Array of product IDs `["gid://shopify/Product/123", "gid://shopify/Product/456"]`

### Caching Strategy

**HomeService:**
- Home page data cached for 15 minutes
- Cache tags: `['home', 'products', 'collections']`
- Cache key includes featured tag and limits

**WishlistService:**
- No caching implemented (real-time data)
- Each request fetches fresh data from Shopify

### Error Handling

Both services implement comprehensive error handling:
- `ShopifyAuthException` - Invalid or expired access tokens
- `ShopifyNotFoundException` - Product or resource not found
- `ShopifyApiException` - API errors from Shopify
- Performance logging for all operations
- Detailed error context in logs

## Testing

To verify the services are working:

```bash
# Check routes are registered
php artisan route:list --path=api/v1/home
php artisan route:list --path=api/v1/wishlist

# Clear caches
php artisan config:clear
php artisan cache:clear

# Test home endpoint
curl http://127.0.0.1:8000/api/v1/home

# Test wishlist (requires valid access token)
curl -H "Authorization: Bearer YOUR_ACCESS_TOKEN" \
     http://127.0.0.1:8000/api/v1/wishlist
```

## Files Created

1. `app/Services/Shopify/HomeService.php`
2. `app/Services/Shopify/WishlistService.php`
3. `app/Contracts/Services/HomeServiceInterface.php`
4. `app/Contracts/Services/WishlistServiceInterface.php`

## Files Modified

1. `app/Providers/AppServiceProvider.php` - Added service bindings
2. `app/Http/Controllers/Api/V1/HomeController.php` - Updated to use interface
3. `app/Http/Controllers/Api/V1/WishlistController.php` - Updated to use interface

## Notes

- Both services follow the existing architecture patterns
- Extend `BaseService` for logging and error handling
- Use dependency injection with interfaces for testability
- Implement proper validation and error handling
- Include performance logging for monitoring
- Support currency context for international stores
