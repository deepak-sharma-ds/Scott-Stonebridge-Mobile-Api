# Guest User Flow Implementation

## Overview

All v1 APIs have been updated to support guest users (unauthenticated access) where appropriate. This allows mobile app users to browse products, view content, and manage carts without requiring authentication.

## Guest-Friendly Endpoints

### 1. Product Endpoints (Public)

All product endpoints are accessible without authentication:

```bash
# List all products
GET /api/v1/products

# Search products
GET /api/v1/products/search?query=shirt

# Get product details
GET /api/v1/products/{handle}

# Get featured products
GET /api/v1/products/featured
```

### 2. Collection Endpoints (Public)

```bash
# List all collections
GET /api/v1/collections

# Get products by collection
GET /api/v1/collections/{handle}/products
```

### 3. Home Endpoint (Public)

**NEW:** Home endpoint is now accessible without authentication.

```bash
# Get home page data (featured products, collections, banners)
GET /api/v1/home
```

**Response:**
```json
{
  "success": true,
  "message": "Home page data retrieved successfully",
  "data": {
    "featured_products": [...],
    "collections": [...],
    "banners": null
  }
}
```

### 4. Newsletter Subscription (Guest & Authenticated)

**UPDATED:** Newsletter subscription now supports both guest and authenticated users.

```bash
# Guest subscription (email only)
POST /api/v1/home/subscribe
Content-Type: application/json

{
  "email": "user@example.com"
}

# Authenticated subscription (updates customer record)
POST /api/v1/home/subscribe
Authorization: Bearer {access_token}
Content-Type: application/json

{
  "email": "user@example.com"
}
```

**Behavior:**
- **Guest users:** Email is logged for future marketing (can be integrated with email service)
- **Authenticated users:** Updates customer's `acceptsMarketing` field in Shopify

### 5. Cart Endpoints (Guest & Authenticated)

Cart operations work for both guest and authenticated users:

```bash
# Create a new cart (guest or authenticated)
POST /api/v1/cart

# Get cart details
GET /api/v1/cart/{cartId}

# Add item to cart
POST /api/v1/cart/{cartId}/items

# Update cart item
PUT /api/v1/cart/{cartId}/items/{lineId}

# Remove cart item
DELETE /api/v1/cart/{cartId}/items/{lineId}

# Associate cart with customer (authenticated only)
PUT /api/v1/cart/{cartId}/buyer
Authorization: Bearer {access_token}
```

### 6. Content/CMS Endpoints (Public)

All content endpoints are public:

```bash
# Get page by handle
GET /api/v1/pages/{handle}

# Get policy page
GET /api/v1/policies/{type}

# List blogs
GET /api/v1/blogs

# List articles in a blog
GET /api/v1/blogs/{blogHandle}/articles

# Get article details
GET /api/v1/blogs/{blogHandle}/articles/{articleHandle}

# Resolve URL to resource
POST /api/v1/resolve
```

### 7. Contact Form (Public)

```bash
# Submit contact form
POST /api/v1/contact
```

## Authentication-Required Endpoints

The following endpoints require authentication (access token):

### Profile Management
- `GET /api/v1/profile` - Get customer profile
- `PUT /api/v1/profile` - Update customer profile
- `POST /api/v1/profile/addresses` - Add address
- `PUT /api/v1/profile/addresses/{id}` - Update address
- `DELETE /api/v1/profile/addresses/{id}` - Delete address

### Wishlist Management
- `GET /api/v1/wishlist` - Get wishlist
- `POST /api/v1/wishlist/items` - Add to wishlist
- `DELETE /api/v1/wishlist/items/{productId}` - Remove from wishlist

### Order Management
- `GET /api/v1/orders` - List orders
- `GET /api/v1/orders/{orderId}` - Get order details

### Authentication
- `GET /api/v1/auth/me` - Get current user
- `POST /api/v1/auth/logout` - Logout

## Implementation Details

### Route Configuration

Routes are organized in `routes/api_v1.php`:

```php
// Public routes (no middleware)
Route::prefix('v1')->middleware([
    'correlation.id',
    'currency',
    'api.logging',
    'rate.limit',
])->group(function () {
    // Products, collections, home, content, contact, cart
});

// Protected routes (with shopify.auth middleware)
Route::middleware(['shopify.auth'])->group(function () {
    // Profile, wishlist, orders
});
```

### Controller Updates

**HomeController:**
- `index()` - No authentication required
- `subscribe()` - Optional authentication (supports both guest and authenticated)

**CartController:**
- All methods support guest users
- `updateBuyerIdentity()` requires authentication

### Service Layer Updates

**HomeService:**
- Added `cacheWithFallback()` method to handle cache stores that don't support tagging
- Cache implementation works with both Redis (with tags) and database (without tags)

### Cache Strategy

```php
protected function cacheWithFallback(string $key, int $ttl, callable $callback, array $tags = [])
{
    try {
        // Try to use cache with tags (Redis, Memcached)
        return Cache::tags($tags)->remember($key, $ttl, $callback);
    } catch (\BadMethodCallException $e) {
        // Fallback to simple cache without tags (Database, File)
        return Cache::remember($key, $ttl, $callback);
    }
}
```

## Mobile App Integration

### Guest Flow

1. **App Launch:**
   - Fetch home page data: `GET /api/v1/home`
   - Display featured products and collections

2. **Browse Products:**
   - List products: `GET /api/v1/products`
   - View product details: `GET /api/v1/products/{handle}`
   - Search products: `GET /api/v1/products/search`

3. **Add to Cart:**
   - Create cart: `POST /api/v1/cart`
   - Add items: `POST /api/v1/cart/{cartId}/items`
   - Store `cartId` locally

4. **Newsletter Subscription:**
   - Subscribe: `POST /api/v1/home/subscribe` with email

5. **Checkout:**
   - Redirect to Shopify checkout with cart ID
   - OR prompt user to login/register

### Authenticated Flow

1. **Login/Register:**
   - Login: `POST /api/v1/auth/login`
   - Register: `POST /api/v1/auth/register`
   - Store `access_token`

2. **Associate Cart:**
   - Link guest cart to customer: `PUT /api/v1/cart/{cartId}/buyer`

3. **Access Protected Features:**
   - View profile: `GET /api/v1/profile`
   - Manage wishlist: `GET /api/v1/wishlist`
   - View orders: `GET /api/v1/orders`

## Testing

### Test Guest Access

```bash
# Home page (no auth)
curl http://127.0.0.1:8000/api/v1/home

# Products (no auth)
curl http://127.0.0.1:8000/api/v1/products

# Newsletter subscription (guest)
curl -X POST http://127.0.0.1:8000/api/v1/home/subscribe \
  -H "Content-Type: application/json" \
  -d '{"email": "guest@example.com"}'

# Create cart (guest)
curl -X POST http://127.0.0.1:8000/api/v1/cart \
  -H "Content-Type: application/json" \
  -d '{}'
```

### Test Authenticated Access

```bash
# Login first
curl -X POST http://127.0.0.1:8000/api/v1/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email": "user@example.com", "password": "password"}'

# Use access token
curl http://127.0.0.1:8000/api/v1/profile \
  -H "Authorization: Bearer {access_token}"

# Newsletter subscription (authenticated)
curl -X POST http://127.0.0.1:8000/api/v1/home/subscribe \
  -H "Authorization: Bearer {access_token}" \
  -H "Content-Type: application/json" \
  -d '{"email": "user@example.com"}'
```

## Benefits

1. **Improved User Experience:**
   - Users can browse without creating an account
   - Faster onboarding and conversion

2. **Flexible Cart Management:**
   - Guest carts can be created and managed
   - Easy migration to authenticated cart

3. **Marketing Opportunities:**
   - Collect guest emails for newsletter
   - Track guest behavior for remarketing

4. **Reduced Friction:**
   - No forced registration
   - Authentication only when needed

## Future Enhancements

1. **Guest Wishlist:**
   - Store wishlist in local storage
   - Sync with server on login

2. **Email Marketing Integration:**
   - Integrate with Klaviyo/Mailchimp for guest subscriptions
   - Send automated welcome emails

3. **Guest Checkout:**
   - Allow guest checkout without registration
   - Optional account creation after purchase

4. **Session Management:**
   - Track guest sessions
   - Personalize experience based on browsing history

## Files Modified

1. `routes/api_v1.php` - Moved home routes to public section
2. `app/Http/Controllers/Api/V1/HomeController.php` - Updated subscribe method for guest support
3. `app/Services/Shopify/HomeService.php` - Added cache fallback for non-tagging stores
4. `docs/Guest-User-Flow-Implementation.md` - This documentation

## Notes

- All public endpoints still have rate limiting applied
- Guest carts expire based on Shopify's cart expiration policy
- Newsletter subscriptions for guests are logged but not stored in Shopify (requires custom implementation)
- Authentication is optional but recommended for full feature access
