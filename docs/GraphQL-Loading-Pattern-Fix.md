# GraphQL Loading Pattern Fix

## Issue Summary

Services were incorrectly loading GraphQL query strings using `GraphQLLoader::load()` and passing the query string to the Shopify API client's `query()` method. The client expects a PATH to the GraphQL file, not the query string itself.

## Root Cause

The pattern was:
```php
$query = $this->graphQLLoader->load('storefront/customer/get_customer_profile');
$response = $this->storefrontClient->query($query, $variables);
```

This caused the error: "Invalid characters in GraphQL path" because the client was trying to load the query string as a file path.

## Solution

The correct pattern is to pass the path directly to the client:
```php
$response = $this->storefrontClient->query('storefront/customer/get_customer_profile', $variables);
```

The `BaseShopifyClient` handles loading GraphQL queries internally via the `GraphQLLoader` facade (see line 68 in `app/Clients/Base/BaseShopifyClient.php`).

## Files Fixed

### 1. AuthService (`app/Services/Shopify/AuthService.php`)
- Removed `GraphQLLoaderService` dependency from constructor
- Fixed methods: `login()`, `register()`, `forgotPassword()`, `resetPassword()`, `logout()`
- All methods now pass paths directly to the client

### 2. ShopifyAuthMiddleware (`app/Http/Middleware/ShopifyAuthMiddleware.php`)
- Removed `GraphQLLoaderService` dependency from constructor
- Fixed `verifyToken()` method to pass path directly to client

### 3. CustomerService (`app/Services/Shopify/CustomerService.php`)
- Removed `GraphQLLoaderService` dependency from constructor
- Fixed methods:
  - `getCustomer()`
  - `updateCustomer()`
  - `addAddress()`
  - `updateAddress()`
  - `deleteAddress()`

### 4. ProductService (`app/Services/Shopify/ProductService.php`)
- Removed `GraphQLLoaderService` dependency from constructor
- Fixed methods:
  - `getAllProducts()`
  - `getProductByHandle()`
  - `searchProducts()`
  - `getFeaturedProducts()`

### 5. CartService (`app/Services/Shopify/CartService.php`)
- Removed `GraphQLLoaderService` dependency from constructor
- Fixed methods:
  - `createCart()`
  - `getCart()`
  - `addLineItem()`
  - `updateLineItem()`
  - `removeLineItem()`
  - `associateCustomer()`

### 6. OrderService (`app/Services/Shopify/OrderService.php`)
- Removed `GraphQLLoaderService` dependency from constructor
- Fixed methods:
  - `getOrders()`
  - `getOrderDetails()`

## Testing Results

After the fixes:
- Login endpoint works correctly (returns proper 401 for invalid credentials)
- `/api/v1/auth/me` endpoint works correctly (returns proper 401 for invalid tokens)
- Cart creation endpoint works correctly (creates empty carts and carts with customer tokens)
- All services now correctly delegate GraphQL loading to the client
- No more "Invalid characters in GraphQL path" errors

## Additional Fix: Empty Cart Input

**Issue**: When creating a cart without an access token, the service was passing an empty PHP array `[]` which gets JSON-encoded as `[]` (JSON array) instead of `{}` (JSON object). Shopify's GraphQL API expects a CartInput object, not an array.

**Error**: `Variable $input of type CartInput! was provided invalid value... Expected [] to be a key-value object.`

**Solution**: Cast empty array to `stdClass` object to ensure it's encoded as `{}`:
```php
// Ensure empty array is encoded as object {} not array []
if (empty($input)) {
    $input = new \stdClass();
}
```

This fix was applied to `CartService::createCart()` method.

## Pattern to Follow

**DO NOT:**
```php
public function __construct(
    protected StorefrontApiClientInterface $storefrontClient,
    protected GraphQLLoaderService $graphQLLoader  // ❌ Don't inject this
) {}

$query = $this->graphQLLoader->load('path/to/query');  // ❌ Don't load manually
$response = $this->storefrontClient->query($query, $variables);
```

**DO:**
```php
public function __construct(
    protected StorefrontApiClientInterface $storefrontClient  // ✅ Only inject the client
) {}

$response = $this->storefrontClient->query('path/to/query', $variables);  // ✅ Pass path directly
```

## Impact

This fix ensures that all Shopify API interactions follow the correct pattern and eliminates a systemic issue that was affecting all service methods. The client now properly handles GraphQL query loading, caching, and validation internally.
