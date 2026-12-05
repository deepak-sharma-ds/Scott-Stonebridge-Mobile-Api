# Shopify ID Route Parameter Fix

## Issue Summary

Laravel routes were returning 404 "route not found" errors when Shopify IDs (which contain forward slashes) were used as route parameters. For example:

```
POST /api/v1/cart/gid://shopify/Cart/hWN8jqfmETKt5YOSR6YiYlK2/items
```

Laravel was interpreting the forward slashes in the cart ID as multiple path segments instead of a single parameter.

## Root Cause

Shopify uses Global IDs (GIDs) in the format `gid://shopify/ResourceType/ID`, which contain forward slashes. By default, Laravel route parameters don't match forward slashes, causing the router to fail to match these routes.

## Solution

Added `where` constraints to route parameters to accept any characters (including forward slashes):

```php
// Before (doesn't work with Shopify IDs)
Route::post('/{cartId}/items', [CartController::class, 'addItem']);

// After (works with URL-encoded Shopify IDs)
Route::post('/{cartId}/items', [CartController::class, 'addItem'])
    ->where('cartId', '.*');
```

The `.*` regex pattern allows the route parameter to match any characters, including forward slashes.

## Files Updated

### routes/api_v1.php

Updated cart routes:
- `GET /api/v1/cart/{cartId}` - Added `->where('cartId', '.*')`
- `POST /api/v1/cart/{cartId}/items` - Added `->where('cartId', '.*')`
- `PUT /api/v1/cart/{cartId}/items/{lineId}` - Added `->where(['cartId' => '.*', 'lineId' => '.*'])`
- `DELETE /api/v1/cart/{cartId}/items/{lineId}` - Added `->where(['cartId' => '.*', 'lineId' => '.*'])`

Updated order routes:
- `GET /api/v1/orders/{orderId}` - Added `->where('orderId', '.*')`

## Usage

Clients must URL-encode Shopify IDs before including them in the URL:

```javascript
// JavaScript example
const cartId = 'gid://shopify/Cart/hWN8jqfmETKt5YOSR6YiYlK2';
const encodedCartId = encodeURIComponent(cartId);
// Result: gid%3A%2F%2Fshopify%2FCart%2FhWN8jqfmETKt5YOSR6YiYlK2

fetch(`/api/v1/cart/${encodedCartId}/items`, {
  method: 'POST',
  body: JSON.stringify({ variant_id: 'gid://shopify/ProductVariant/123', quantity: 1 })
});
```

```php
// PHP example
$cartId = 'gid://shopify/Cart/hWN8jqfmETKt5YOSR6YiYlK2';
$encodedCartId = urlencode($cartId);
// Result: gid%3A%2F%2Fshopify%2FCart%2FhWN8jqfmETKt5YOSR6YiYlK2
```

```python
# Python example
from urllib.parse import quote

cart_id = 'gid://shopify/Cart/hWN8jqfmETKt5YOSR6YiYlK2'
encoded_cart_id = quote(cart_id, safe='')
# Result: gid%3A%2F%2Fshopify%2FCart%2FhWN8jqfmETKt5YOSR6YiYlK2
```

## Testing

The fix was tested with URL-encoded Shopify cart IDs:

```bash
# Before fix: 404 Not Found
POST /api/v1/cart/gid%3A%2F%2Fshopify%2FCart%2FhWN8jqfmETKt5YOSR6YiYlK2/items

# After fix: Route found, returns appropriate response (422, 200, etc.)
POST /api/v1/cart/gid%3A%2F%2Fshopify%2FCart%2FhWN8jqfmETKt5YOSR6YiYlK2/items
```

## Impact

This fix ensures that all cart and order endpoints work correctly with Shopify's GID format. Clients can now:
- Get cart details by ID
- Add items to cart
- Update cart items
- Remove cart items
- Get order details by ID

All endpoints now properly handle URL-encoded Shopify IDs.

## Important Notes

1. **URL Encoding is Required**: Clients MUST URL-encode Shopify IDs before including them in URLs
2. **Laravel Auto-Decodes**: Laravel automatically decodes URL-encoded parameters, so controllers receive the original GID format
3. **No Code Changes Needed**: Controllers don't need any changes - they receive the decoded GID as expected
4. **Backward Compatible**: This change doesn't break existing functionality

## Related Resources

- [Laravel Route Parameters Documentation](https://laravel.com/docs/routing#parameters-regular-expression-constraints)
- [Shopify GraphQL Global ID Format](https://shopify.dev/docs/api/usage/gids)
- [URL Encoding Standards (RFC 3986)](https://datatracker.ietf.org/doc/html/rfc3986)
