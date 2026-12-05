# ApiResponse Trait Usage Examples

## Overview

The `ApiResponse` trait provides utility methods for working with Shopify GraphQL responses. It's designed to work alongside `BaseApiController` for building standardized API responses.

## Architecture

- **BaseApiController**: Provides `success()` and `error()` methods with correlation ID and version tracking
- **ApiResponse Trait**: Provides edge/node flattening, pagination formatting, and field cleaning utilities

## Usage Patterns

### Pattern 1: Using ApiResponse with BaseApiController

Controllers extending `BaseApiController` can use the `ApiResponse` trait for Shopify data transformation:

```php
use App\Http\Controllers\Base\BaseApiController;
use App\Traits\ApiResponse;

class ProductController extends BaseApiController
{
    use ApiResponse;

    public function index(Request $request)
    {
        // Fetch from Shopify
        $response = $this->shopifyClient->query('products', [
            'first' => 20,
            'after' => $request->input('cursor'),
        ]);

        // Parse edges and flatten
        $parsed = $this->parseEdges($response, 'data.products');
        
        // Return using BaseApiController's success method
        return $this->successWithPagination(
            'Products fetched successfully',
            ['products' => $parsed['items']],
            $parsed['pagination']
        );
    }
}
```

### Pattern 2: Flattening Nested Shopify Data

```php
public function show(string $handle)
{
    $response = $this->shopifyClient->query('product', ['handle' => $handle]);
    
    // Flatten nested edges (images, variants, etc.)
    $product = $this->flattenEdges($response['data']['product']);
    
    // Remove internal Shopify fields
    $product = $this->removeInternalFields($product);
    
    return $this->success('Product fetched successfully', [
        'product' => $product
    ]);
}
```

### Pattern 3: Custom Pagination Metadata

```php
public function search(Request $request)
{
    $response = $this->shopifyClient->query('search', [
        'query' => $request->input('q'),
        'first' => 20,
    ]);

    $connection = $response['data']['products'];
    $parsed = $this->parseConnection($connection, 'products');
    
    // Add custom pagination metadata
    $pagination = $this->formatPagination(
        $parsed['pagination']['next_cursor'],
        $parsed['pagination']['has_more'],
        $connection['totalCount'] ?? null
    );

    return $this->successWithPagination(
        'Search results',
        ['products' => $parsed['products']],
        $pagination
    );
}
```

### Pattern 4: Standalone Usage (Without BaseApiController)

The trait can also be used independently:

```php
use App\Traits\ApiResponse;
use Illuminate\Http\Controller;

class LegacyController extends Controller
{
    use ApiResponse;

    public function getProducts()
    {
        $shopifyData = $this->fetchFromShopify();
        
        $parsed = $this->parseConnection($shopifyData['products']);
        
        return $this->successResponse(
            'Products fetched',
            ['products' => $parsed['items']],
            ['pagination' => $parsed['pagination']]
        );
    }
}
```

## Method Reference

### Response Methods

#### `successResponse(string $message, array $data = [], array $meta = [], int $statusCode = 200)`

Creates a standardized success response.

```php
return $this->successResponse(
    'Operation successful',
    ['result' => $data],
    ['custom_field' => 'value']
);

// Output:
// {
//   "success": true,
//   "message": "Operation successful",
//   "data": {"result": {...}},
//   "meta": {
//     "timestamp": "2025-01-20T10:30:00Z",
//     "custom_field": "value"
//   }
// }
```

#### `errorResponse(string $message, array $data = [], array $meta = [], int $statusCode = 500)`

Creates a standardized error response.

```php
return $this->errorResponse(
    'Resource not found',
    [],
    ['error_code' => 'NOT_FOUND'],
    404
);

// Output:
// {
//   "success": false,
//   "message": "Resource not found",
//   "data": {},
//   "meta": {
//     "timestamp": "2025-01-20T10:30:00Z",
//     "error_code": "NOT_FOUND"
//   }
// }
```

### Edge/Node Parsing Methods

#### `parseConnection(?array $connection, string $itemsKey = 'items')`

Parses a Shopify GraphQL connection into items and pagination.

```php
$connection = [
    'edges' => [
        ['node' => ['id' => '1', 'title' => 'Product 1']],
        ['node' => ['id' => '2', 'title' => 'Product 2']],
    ],
    'pageInfo' => [
        'endCursor' => 'abc123',
        'hasNextPage' => true,
    ],
];

$result = $this->parseConnection($connection, 'products');

// Returns:
// [
//   'products' => [
//     ['id' => '1', 'title' => 'Product 1'],
//     ['id' => '2', 'title' => 'Product 2']
//   ],
//   'pagination' => [
//     'next_cursor' => 'abc123',
//     'has_more' => true
//   ]
// ]
```

#### `parseEdges(array $data, string $key, string $itemsKey = 'items')`

Convenience method for parsing nested connections.

```php
$response = [
    'data' => [
        'products' => [
            'edges' => [...],
            'pageInfo' => [...]
        ]
    ]
];

$result = $this->parseEdges($response, 'data.products', 'products');
```

#### `flattenEdges($data)`

Recursively flattens all edge/node structures in nested data.

```php
$product = [
    'id' => 'product_1',
    'title' => 'Product',
    'images' => [
        'edges' => [
            ['node' => ['url' => 'img1.jpg']],
            ['node' => ['url' => 'img2.jpg']],
        ]
    ],
    'variants' => [
        'edges' => [
            ['node' => ['id' => 'v1', 'title' => 'Small']],
        ]
    ]
];

$flattened = $this->flattenEdges($product);

// Returns:
// [
//   'id' => 'product_1',
//   'title' => 'Product',
//   'images' => [
//     ['url' => 'img1.jpg'],
//     ['url' => 'img2.jpg']
//   ],
//   'variants' => [
//     ['id' => 'v1', 'title' => 'Small']
//   ]
// ]
```

### Utility Methods

#### `formatPagination(?string $nextCursor, bool $hasMore, ?int $totalCount = null)`

Formats pagination metadata.

```php
$pagination = $this->formatPagination('cursor_123', true, 50);

// Returns:
// [
//   'next_cursor' => 'cursor_123',
//   'has_more' => true,
//   'total_count' => 50
// ]
```

#### `removeInternalFields(array $data, array $fieldsToRemove = [])`

Removes Shopify internal fields and optionally custom fields.

```php
$data = [
    'id' => '123',
    'title' => 'Product',
    '__typename' => 'Product',
    'admin_graphql_api_id' => 'gid://shopify/Product/123',
    'internal_flag' => true,
];

$cleaned = $this->removeInternalFields($data, ['internal_flag']);

// Returns:
// [
//   'id' => '123',
//   'title' => 'Product'
// ]
```

## Best Practices

### 1. Always Flatten Shopify Responses

```php
// ✅ Good
$product = $this->flattenEdges($shopifyResponse['data']['product']);
return $this->success('Product fetched', ['product' => $product]);

// ❌ Bad - exposes raw edge/node structure
return $this->success('Product fetched', $shopifyResponse['data']);
```

### 2. Use Pagination Metadata Consistently

```php
// ✅ Good
$parsed = $this->parseConnection($connection);
return $this->successWithPagination(
    'Products fetched',
    ['products' => $parsed['items']],
    $parsed['pagination']
);

// ❌ Bad - inconsistent pagination structure
return $this->success('Products fetched', [
    'products' => $items,
    'cursor' => $cursor,
    'more' => $hasMore
]);
```

### 3. Remove Internal Fields Before Returning

```php
// ✅ Good
$product = $this->flattenEdges($shopifyProduct);
$product = $this->removeInternalFields($product);
return $this->success('Product fetched', ['product' => $product]);

// ❌ Bad - exposes __typename and other internal fields
return $this->success('Product fetched', ['product' => $shopifyProduct]);
```

### 4. Combine with BaseApiController Methods

```php
// ✅ Good - uses BaseApiController's correlation ID and version tracking
class ProductController extends BaseApiController
{
    use ApiResponse;

    public function index()
    {
        $parsed = $this->parseConnection($connection);
        return $this->successWithPagination(...); // Uses BaseApiController method
    }
}

// ❌ Less ideal - loses correlation ID and version tracking
class ProductController extends Controller
{
    use ApiResponse;

    public function index()
    {
        $parsed = $this->parseConnection($connection);
        return $this->successResponse(...); // Doesn't include correlation ID
    }
}
```

## Testing

When testing controllers using `ApiResponse`:

```php
public function test_product_list_flattens_edges()
{
    // Mock Shopify response with edges/nodes
    $this->mockShopifyClient([
        'data' => [
            'products' => [
                'edges' => [
                    ['node' => ['id' => '1', 'title' => 'Product 1']],
                ],
                'pageInfo' => ['hasNextPage' => false]
            ]
        ]
    ]);

    $response = $this->getJson('/api/v1/products');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'success',
            'message',
            'data' => [
                'products' => [
                    '*' => ['id', 'title'] // Flattened, no 'node' wrapper
                ]
            ],
            'meta' => [
                'pagination' => ['next_cursor', 'has_more']
            ]
        ]);
}
```

## See Also

- [Migration Guide](./ApiResponse-Migration-Guide.md) - Migrating from ShopifyResponseFormatter
- [BaseApiController Documentation](../app/Http/Controllers/Base/BaseApiController.php)
- [Test Examples](../tests/Unit/Traits/ApiResponseTest.php)
