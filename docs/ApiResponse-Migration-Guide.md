# ApiResponse Trait Migration Guide

## Overview

The `ShopifyResponseFormatter` trait has been refactored into the new `ApiResponse` trait to align with enterprise patterns and provide enhanced functionality. This guide helps you migrate existing code to use the new trait.

## What Changed?

### Trait Name
- **Old**: `App\Traits\ShopifyResponseFormatter`
- **New**: `App\Traits\ApiResponse`

### Method Names

| Old Method | New Method | Notes |
|------------|------------|-------|
| `success()` | `successResponse()` | Enhanced with meta field support |
| `fail()` | `errorResponse()` | Enhanced with meta field support |
| `parseEdges()` | `parseEdges()` | Same signature, enhanced output |
| `parseConnection()` | `parseConnection()` | Enhanced with pagination key |
| `refineNestedEdges()` | `flattenEdges()` | Renamed for clarity |

### Response Format Changes

#### Old Format (ShopifyResponseFormatter)
```json
{
  "status": 200,
  "message": "Success",
  "data": {...}
}
```

#### New Format (ApiResponse)
```json
{
  "success": true,
  "message": "Success",
  "data": {...},
  "meta": {
    "timestamp": "2025-01-20T10:30:00Z"
  }
}
```

## Migration Steps

### Step 1: Update the Use Statement

**Before:**
```php
use App\Traits\ShopifyResponseFormatter;

class ProductController extends Controller
{
    use ShopifyResponseFormatter;
}
```

**After:**
```php
use App\Traits\ApiResponse;

class ProductController extends Controller
{
    use ApiResponse;
}
```

### Step 2: Update Success Responses

**Before:**
```php
return $this->success('Products fetched successfully', [
    'products' => $products
]);
```

**After:**
```php
return $this->successResponse('Products fetched successfully', [
    'products' => $products
]);

// Or with metadata:
return $this->successResponse(
    'Products fetched successfully',
    ['products' => $products],
    ['correlation_id' => $correlationId]
);
```

### Step 3: Update Error Responses

**Before:**
```php
return $this->fail('Product not found', null, 404);
```

**After:**
```php
return $this->errorResponse(
    'Product not found',
    [],
    ['error_code' => 'PRODUCT_NOT_FOUND'],
    404
);
```

### Step 4: Update Edge/Node Parsing

**Before:**
```php
$result = $this->parseConnection($connection, 'products');
// Returns: ['products' => [...], 'next_cursor' => '...', 'has_more' => true]
```

**After:**
```php
$result = $this->parseConnection($connection, 'products');
// Returns: ['products' => [...], 'pagination' => ['next_cursor' => '...', 'has_more' => true]]
```

### Step 5: Update Nested Edge Flattening

**Before:**
```php
$flattened = $this->refineNestedEdges($data);
```

**After:**
```php
$flattened = $this->flattenEdges($data);
```

## New Features in ApiResponse

### 1. Pagination Metadata Formatting

```php
$pagination = $this->formatPagination('cursor_123', true, 50);
// Returns: ['next_cursor' => 'cursor_123', 'has_more' => true, 'total_count' => 50]
```

### 2. Remove Internal Fields

```php
$cleaned = $this->removeInternalFields($data);
// Removes __typename, admin_graphql_api_id automatically

$cleaned = $this->removeInternalFields($data, ['internal_flag', 'debug_info']);
// Also removes custom fields
```

### 3. Enhanced Metadata Support

```php
return $this->successResponse(
    'Operation successful',
    ['result' => $result],
    [
        'correlation_id' => $correlationId,
        'version' => 'v1',
        'cache_hit' => true,
    ]
);
```

## Backward Compatibility

The old `ShopifyResponseFormatter` trait is **deprecated but still functional**. It will continue to work for existing controllers to prevent breaking changes. However, all new code should use `ApiResponse`.

### Deprecation Timeline

- **Current**: Both traits are available
- **Phase 1** (Next 3 months): Migrate existing controllers gradually
- **Phase 2** (After 6 months): Remove `ShopifyResponseFormatter` trait

## Testing Your Migration

After migrating a controller, verify:

1. **Response Structure**: Check that responses include `success`, `message`, `data`, and `meta` fields
2. **HTTP Status Codes**: Verify status codes match the `success` field (2xx = true, 4xx/5xx = false)
3. **Pagination**: Ensure pagination data is nested under `pagination` key
4. **Edge Flattening**: Verify Shopify edge/node structures are properly flattened

### Example Test

```php
public function test_product_list_returns_standard_format()
{
    $response = $this->getJson('/api/v1/products');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'success',
            'message',
            'data' => [
                'products',
                'pagination' => ['next_cursor', 'has_more']
            ],
            'meta' => ['timestamp']
        ])
        ->assertJson(['success' => true]);
}
```

## Common Migration Patterns

### Pattern 1: Simple Success Response

**Before:**
```php
return self::success('Operation completed', $data);
```

**After:**
```php
return $this->successResponse('Operation completed', $data);
```

### Pattern 2: Error with Status Code

**Before:**
```php
return self::fail('Validation failed', $errors, 422);
```

**After:**
```php
return $this->errorResponse(
    'Validation failed',
    ['errors' => $errors],
    ['error_code' => 'VALIDATION_ERROR'],
    422
);
```

### Pattern 3: Paginated Response

**Before:**
```php
$parsed = self::parseEdges($response, 'data.products');
return self::success('Products fetched', $parsed);
```

**After:**
```php
$parsed = $this->parseEdges($response, 'data.products');
return $this->successResponse('Products fetched', [
    'products' => $parsed['items']
], [
    'pagination' => $parsed['pagination']
]);
```

## Need Help?

If you encounter issues during migration:

1. Check the test file: `tests/Unit/Traits/ApiResponseTest.php`
2. Review the trait documentation in `app/Traits/ApiResponse.php`
3. Compare with migrated controllers in `app/Http/Controllers/Base/`

## Benefits of Migration

- ✅ Consistent response format across all endpoints
- ✅ Better metadata support (correlation IDs, timestamps, versions)
- ✅ Cleaner pagination structure
- ✅ Enhanced edge/node flattening
- ✅ Automatic internal field removal
- ✅ Comprehensive test coverage
- ✅ Aligns with enterprise architecture patterns
