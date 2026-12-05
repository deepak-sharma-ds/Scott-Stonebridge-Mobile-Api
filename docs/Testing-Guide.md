# Testing Guide

## Overview

This guide covers the comprehensive testing strategy for the Laravel Shopify Middleware API refactoring. The testing approach emphasizes correctness, reliability, and maintainability through unit tests, integration tests, and property-based tests.

---

## Testing Philosophy

### Test Pyramid

```
        /\
       /  \
      / E2E \
     /--------\
    /Integration\
   /--------------\
  /   Unit Tests   \
 /------------------\
```

1. **Unit Tests** (Base): Test individual components in isolation
2. **Integration Tests** (Middle): Test interactions between layers
3. **End-to-End Tests** (Top): Test complete user flows

### Testing Principles

1. **Test Behavior, Not Implementation**: Focus on what code does, not how
2. **Isolation**: Each test should be independent
3. **Clarity**: Tests should be readable and self-documenting
4. **Speed**: Unit tests should run quickly
5. **Reliability**: Tests should be deterministic

---

## Test Structure

### Directory Organization

```
tests/
├── Unit/                          # Unit tests
│   ├── DTOs/                      # DTO tests
│   ├── Resources/                 # API Resource tests
│   ├── Services/                  # Service tests
│   ├── Clients/                   # Client tests
│   ├── Middleware/                # Middleware tests
│   ├── Traits/                    # Trait tests
│   └── Exceptions/                # Exception tests
├── Feature/                       # Integration tests
│   └── Api/
│       └── V1/                    # API endpoint tests
├── Helpers/                       # Test helpers
│   ├── ShopifyResponseFactory.php # Mock response factory
│   └── MockShopifyClient.php      # Mock client
└── Examples/                      # Example tests
```

---

## Unit Testing

### Testing DTOs

DTOs should validate data integrity and type safety.

**Example: ProductDTO Test**

```php
<?php

namespace Tests\Unit\DTOs;

use App\DTOs\Product\ProductDTO;
use PHPUnit\Framework\TestCase;

class ProductDTOTest extends TestCase
{
    public function test_it_creates_dto_from_valid_data(): void
    {
        $dto = new ProductDTO(
            id: 'gid://shopify/Product/123',
            title: 'Test Product',
            handle: 'test-product',
            description: 'Description',
            vendor: 'Vendor',
            productType: 'Type',
            tags: ['tag1', 'tag2'],
            availableForSale: true,
            images: [],
            variants: [],
            options: [],
            publishedAt: '2024-01-01T00:00:00Z',
            updatedAt: '2024-01-01T00:00:00Z'
        );

        $this->assertEquals('gid://shopify/Product/123', $dto->id);
        $this->assertEquals('Test Product', $dto->title);
        $this->assertEquals('test-product', $dto->handle);
    }

    public function test_it_throws_exception_for_empty_id(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Product ID is required');

        new ProductDTO(
            id: '',
            title: 'Test Product',
            handle: 'test-product',
            // ... other fields
        );
    }

    public function test_it_converts_to_array(): void
    {
        $dto = new ProductDTO(/* ... */);
        $array = $dto->toArray();

        $this->assertIsArray($array);
        $this->assertArrayHasKey('id', $array);
        $this->assertArrayHasKey('title', $array);
    }

    public function test_it_creates_from_shopify_response(): void
    {
        $shopifyData = [
            'id' => 'gid://shopify/Product/123',
            'title' => 'Test Product',
            'handle' => 'test-product',
            // ... other fields
        ];

        $dto = ProductDTO::fromShopifyResponse($shopifyData);

        $this->assertInstanceOf(ProductDTO::class, $dto);
        $this->assertEquals('gid://shopify/Product/123', $dto->id);
    }
}
```

### Testing Services

Services should be tested with mocked dependencies.

**Example: ProductService Test**

```php
<?php

namespace Tests\Unit\Services;

use App\Contracts\Shopify\StorefrontApiClientInterface;
use App\DTOs\Product\ProductDTO;
use App\Services\Shopify\ProductService;
use Illuminate\Support\Collection;
use Mockery;
use Tests\TestCase;

class ProductServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_it_gets_all_products(): void
    {
        // Arrange
        $mockClient = Mockery::mock(StorefrontApiClientInterface::class);
        $mockClient->shouldReceive('query')
            ->once()
            ->with('storefront/products/get_products', Mockery::type('array'))
            ->andReturn([
                'data' => [
                    'products' => [
                        'edges' => [
                            [
                                'node' => [
                                    'id' => 'gid://shopify/Product/123',
                                    'title' => 'Test Product',
                                    'handle' => 'test-product',
                                    // ... other fields
                                ]
                            ]
                        ]
                    ]
                ]
            ]);

        $service = new ProductService($mockClient);

        // Act
        $result = $service->getAllProducts(10, null, []);

        // Assert
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertCount(1, $result);
        $this->assertInstanceOf(ProductDTO::class, $result->first());
    }

    public function test_it_gets_product_by_handle(): void
    {
        // Arrange
        $mockClient = Mockery::mock(StorefrontApiClientInterface::class);
        $mockClient->shouldReceive('query')
            ->once()
            ->andReturn([
                'data' => [
                    'productByHandle' => [
                        'id' => 'gid://shopify/Product/123',
                        'title' => 'Test Product',
                        'handle' => 'test-product',
                        // ... other fields
                    ]
                ]
            ]);

        $service = new ProductService($mockClient);

        // Act
        $result = $service->getProductByHandle('test-product');

        // Assert
        $this->assertInstanceOf(ProductDTO::class, $result);
        $this->assertEquals('test-product', $result->handle);
    }
}
```

### Testing Middleware

Middleware should be tested with mock requests and responses.

**Example: CurrencyMiddleware Test**

```php
<?php

namespace Tests\Unit\Middleware;

use App\Http\Middleware\CurrencyMiddleware;
use Illuminate\Http\Request;
use Tests\TestCase;

class CurrencyMiddlewareTest extends TestCase
{
    public function test_it_extracts_currency_from_header(): void
    {
        // Arrange
        $request = Request::create('/api/v1/products', 'GET');
        $request->headers->set('X-Currency', 'USD');
        $middleware = new CurrencyMiddleware();

        // Act
        $middleware->handle($request, function ($req) {
            // Assert
            $this->assertEquals('USD', $req->get('currency'));
            return response()->json(['success' => true]);
        });
    }

    public function test_it_uses_default_currency_when_not_provided(): void
    {
        // Arrange
        $request = Request::create('/api/v1/products', 'GET');
        $middleware = new CurrencyMiddleware();

        // Act
        $middleware->handle($request, function ($req) {
            // Assert
            $this->assertEquals('GBP', $req->get('currency'));
            return response()->json(['success' => true]);
        });
    }

    public function test_it_validates_currency_code(): void
    {
        // Arrange
        $request = Request::create('/api/v1/products', 'GET');
        $request->headers->set('X-Currency', 'INVALID');
        $middleware = new CurrencyMiddleware();

        // Act
        $response = $middleware->handle($request, function ($req) {
            return response()->json(['success' => true]);
        });

        // Assert
        $this->assertEquals(422, $response->getStatusCode());
    }
}
```

---

## Integration Testing

### Testing API Endpoints

Integration tests verify complete request/response cycles.

**Example: Product Endpoints Test**

```php
<?php

namespace Tests\Feature\Api\V1;

use App\Contracts\Shopify\StorefrontApiClientInterface;
use Tests\Helpers\ShopifyResponseFactory;
use Tests\Mocks\MockShopifyClient;
use Tests\TestCase;

class ProductEndpointsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Bind mock client
        $this->app->singleton(
            StorefrontApiClientInterface::class,
            MockShopifyClient::class
        );
    }

    public function test_get_products_returns_standardized_response(): void
    {
        // Arrange
        $mockClient = app(StorefrontApiClientInterface::class);
        $mockClient->mockResponse(
            'storefront/products/get_products',
            ShopifyResponseFactory::productsConnection([
                ShopifyResponseFactory::product([
                    'id' => 'gid://shopify/Product/123',
                    'title' => 'Test Product',
                    'handle' => 'test-product',
                ])
            ])
        );

        // Act
        $response = $this->getJson('/api/v1/products?limit=10');

        // Assert
        $response->assertStatus(200);
        $response->assertJsonStructure([
            'success',
            'message',
            'data' => [
                'products' => [
                    '*' => [
                        'id',
                        'title',
                        'handle',
                        'description',
                        'vendor',
                        'product_type',
                        'tags',
                        'available_for_sale',
                        'images',
                        'variants',
                        'options',
                    ]
                ],
                'pagination' => [
                    'next_cursor',
                    'has_more',
                ]
            ],
            'meta' => [
                'correlation_id',
                'timestamp',
                'version',
            ]
        ]);

        $this->assertTrue($response->json('success'));
        $this->assertEquals('v1', $response->json('meta.version'));
    }

    public function test_get_product_by_handle_returns_product_detail(): void
    {
        // Arrange
        $mockClient = app(StorefrontApiClientInterface::class);
        $mockClient->mockResponse(
            'storefront/products/get_product_by_handle',
            ShopifyResponseFactory::successResponse('productByHandle', 
                ShopifyResponseFactory::product([
                    'id' => 'gid://shopify/Product/123',
                    'title' => 'Test Product',
                    'handle' => 'test-product',
                ])
            )
        );

        // Act
        $response = $this->getJson('/api/v1/products/test-product');

        // Assert
        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'product' => [
                    'handle' => 'test-product',
                ]
            ]
        ]);
    }

    public function test_get_products_with_currency_header(): void
    {
        // Arrange
        $mockClient = app(StorefrontApiClientInterface::class);
        $mockClient->mockResponse(
            'storefront/products/get_products',
            ShopifyResponseFactory::productsConnection([
                ShopifyResponseFactory::product()
            ])
        );

        // Act
        $response = $this->getJson('/api/v1/products', [
            'X-Currency' => 'USD'
        ]);

        // Assert
        $response->assertStatus(200);
        // Verify currency was passed to Shopify
        $this->assertEquals('USD', $mockClient->getLastRequestVariables()['currency'] ?? null);
    }
}
```

### Testing Authentication Flow

```php
<?php

namespace Tests\Feature\Api\V1;

use App\Contracts\Shopify\StorefrontApiClientInterface;
use Tests\Helpers\ShopifyResponseFactory;
use Tests\Mocks\MockShopifyClient;
use Tests\TestCase;

class AuthEndpointsTest extends TestCase
{
    public function test_login_returns_access_token(): void
    {
        // Arrange
        $mockClient = app(StorefrontApiClientInterface::class);
        $mockClient->mockResponse(
            'storefront/auth/customer_access_token_create',
            ShopifyResponseFactory::successResponse('customerAccessTokenCreate', [
                'customerAccessToken' => [
                    'accessToken' => 'test_token_123',
                    'expiresAt' => '2025-02-20T10:30:00Z',
                ],
                'customerUserErrors' => [],
            ])
        );

        // Act
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'test@example.com',
            'password' => 'password123',
        ]);

        // Assert
        $response->assertStatus(200);
        $response->assertJsonStructure([
            'success',
            'message',
            'data' => [
                'access_token',
                'expires_at',
            ],
            'meta',
        ]);

        $this->assertEquals('test_token_123', $response->json('data.access_token'));
    }

    public function test_get_current_customer_requires_authentication(): void
    {
        // Act
        $response = $this->getJson('/api/v1/auth/me');

        // Assert
        $response->assertStatus(401);
        $response->assertJson([
            'success' => false,
        ]);
    }

    public function test_get_current_customer_with_valid_token(): void
    {
        // Arrange
        $mockClient = app(StorefrontApiClientInterface::class);
        $mockClient->mockResponse(
            'storefront/customer/get_customer',
            ShopifyResponseFactory::successResponse('customer', 
                ShopifyResponseFactory::customer([
                    'id' => 'gid://shopify/Customer/123',
                    'email' => 'test@example.com',
                ])
            )
        );

        // Act
        $response = $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer test_token_123'
        ]);

        // Assert
        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'customer' => [
                    'email' => 'test@example.com',
                ]
            ]
        ]);
    }
}
```

---

## Test Helpers

### MockShopifyClient

Mock client for testing without real Shopify API calls:

```php
<?php

namespace Tests\Mocks;

use App\Contracts\Shopify\ShopifyClientInterface;

class MockShopifyClient implements ShopifyClientInterface
{
    protected array $responses = [];
    protected array $requestHistory = [];

    public function mockResponse(string $queryPath, array $response): void
    {
        $this->responses[$queryPath] = $response;
    }

    public function query(string $queryPath, array $variables = []): array
    {
        $this->requestHistory[] = [
            'query' => $queryPath,
            'variables' => $variables,
            'timestamp' => now(),
        ];

        if (!isset($this->responses[$queryPath])) {
            throw new \RuntimeException("No mock response set for query: {$queryPath}");
        }

        return $this->responses[$queryPath];
    }

    public function getLastRequestVariables(): array
    {
        return end($this->requestHistory)['variables'] ?? [];
    }

    public function getRequestHistory(): array
    {
        return $this->requestHistory;
    }

    public function clearHistory(): void
    {
        $this->requestHistory = [];
    }
}
```

### ShopifyResponseFactory

Factory for generating realistic test data:

```php
<?php

namespace Tests\Helpers;

class ShopifyResponseFactory
{
    public static function product(array $overrides = []): array
    {
        return array_merge([
            'id' => 'gid://shopify/Product/' . rand(1000, 9999),
            'title' => 'Test Product',
            'handle' => 'test-product-' . rand(100, 999),
            'description' => 'Test product description',
            'vendor' => 'Test Vendor',
            'productType' => 'Test Type',
            'tags' => ['test', 'sample'],
            'availableForSale' => true,
            'images' => [
                [
                    'url' => 'https://cdn.shopify.com/test.jpg',
                    'altText' => 'Test image',
                ]
            ],
            'variants' => [
                self::productVariant(),
            ],
            'options' => [],
            'publishedAt' => '2024-01-01T00:00:00Z',
            'updatedAt' => '2024-01-01T00:00:00Z',
        ], $overrides);
    }

    public static function productVariant(array $overrides = []): array
    {
        return array_merge([
            'id' => 'gid://shopify/ProductVariant/' . rand(1000, 9999),
            'title' => 'Default Title',
            'price' => '29.99',
            'compareAtPrice' => null,
            'availableForSale' => true,
            'sku' => 'TEST-SKU-' . rand(100, 999),
            'quantityAvailable' => 10,
        ], $overrides);
    }

    public static function cart(array $overrides = []): array
    {
        return array_merge([
            'id' => 'gid://shopify/Cart/' . uniqid(),
            'checkoutUrl' => 'https://store.myshopify.com/cart/c/' . uniqid(),
            'lines' => [],
            'cost' => [
                'subtotalAmount' => ['amount' => '0.00', 'currencyCode' => 'GBP'],
                'totalAmount' => ['amount' => '0.00', 'currencyCode' => 'GBP'],
            ],
            'buyerIdentity' => null,
            'createdAt' => now()->toIso8601String(),
            'updatedAt' => now()->toIso8601String(),
        ], $overrides);
    }

    public static function customer(array $overrides = []): array
    {
        return array_merge([
            'id' => 'gid://shopify/Customer/' . rand(1000, 9999),
            'email' => 'test@example.com',
            'firstName' => 'John',
            'lastName' => 'Doe',
            'phone' => '+44 1234 567890',
            'addresses' => ['edges' => []],
            'tags' => [],
            'acceptsMarketing' => false,
            'createdAt' => '2024-01-01T00:00:00Z',
        ], $overrides);
    }

    public static function successResponse(string $queryName, array $data): array
    {
        return [
            'data' => [
                $queryName => $data,
            ],
        ];
    }

    public static function productsConnection(array $products): array
    {
        return [
            'data' => [
                'products' => [
                    'edges' => array_map(fn($product) => ['node' => $product], $products),
                    'pageInfo' => [
                        'hasNextPage' => false,
                        'endCursor' => null,
                    ],
                ],
            ],
        ];
    }
}
```

---

## Running Tests

### Run All Tests

```bash
php artisan test
```

### Run Specific Test Suite

```bash
# Unit tests only
php artisan test --testsuite=Unit

# Feature tests only
php artisan test --testsuite=Feature
```

### Run Specific Test File

```bash
php artisan test tests/Unit/DTOs/ProductDTOTest.php
```

### Run with Coverage

```bash
php artisan test --coverage
```

### Run with Parallel Execution

```bash
php artisan test --parallel
```

---

## Test Coverage Goals

### Coverage Targets

- **Unit Tests**: 90%+ coverage
- **Integration Tests**: All critical paths
- **DTOs**: 100% coverage
- **Services**: 90%+ coverage
- **Controllers**: 85%+ coverage
- **Middleware**: 90%+ coverage

### Measuring Coverage

```bash
# Generate HTML coverage report
php artisan test --coverage-html coverage-report

# View coverage summary
php artisan test --coverage --min=80
```

---

## Best Practices

### 1. Test Naming

Use descriptive test names that explain what is being tested:

```php
// Good
public function test_it_creates_cart_for_guest_user(): void

// Bad
public function test_cart(): void
```

### 2. Arrange-Act-Assert Pattern

Structure tests clearly:

```php
public function test_example(): void
{
    // Arrange - Set up test data and mocks
    $mockClient = Mockery::mock(ClientInterface::class);
    $service = new Service($mockClient);

    // Act - Execute the code being tested
    $result = $service->doSomething();

    // Assert - Verify the results
    $this->assertEquals('expected', $result);
}
```

### 3. Test One Thing

Each test should verify one specific behavior:

```php
// Good - Tests one behavior
public function test_it_validates_required_email(): void
{
    $this->expectException(ValidationException::class);
    new CustomerDTO(id: '123', email: '');
}

// Bad - Tests multiple behaviors
public function test_customer_dto(): void
{
    // Tests validation, creation, and serialization
}
```

### 4. Use Data Providers

For testing multiple scenarios:

```php
/**
 * @dataProvider invalidEmailProvider
 */
public function test_it_validates_email_format(string $email): void
{
    $this->expectException(ValidationException::class);
    new CustomerDTO(id: '123', email: $email);
}

public static function invalidEmailProvider(): array
{
    return [
        ['invalid'],
        ['@example.com'],
        ['user@'],
        [''],
    ];
}
```

### 5. Clean Up After Tests

```php
protected function tearDown(): void
{
    Mockery::close();
    parent::tearDown();
}
```

---

## Continuous Integration

### GitHub Actions Example

```yaml
name: Tests

on: [push, pull_request]

jobs:
  test:
    runs-on: ubuntu-latest

    services:
      redis:
        image: redis:7
        ports:
          - 6379:6379

    steps:
      - uses: actions/checkout@v3

      - name: Setup PHP
        uses: shivammathur/setup-php@v2
        with:
          php-version: '8.2'
          extensions: mbstring, xml, ctype, json, redis
          coverage: xdebug

      - name: Install Dependencies
        run: composer install --prefer-dist --no-progress

      - name: Copy Environment File
        run: cp .env.testing .env

      - name: Generate Application Key
        run: php artisan key:generate

      - name: Run Tests
        run: php artisan test --coverage --min=80

      - name: Upload Coverage
        uses: codecov/codecov-action@v3
        with:
          files: ./coverage.xml
```

---

## Troubleshooting Tests

### Common Issues

**Issue: Tests fail with "Class not found"**
```bash
composer dump-autoload
```

**Issue: Mock not working**
```php
// Ensure you're binding the interface, not the concrete class
$this->app->singleton(ServiceInterface::class, MockService::class);
```

**Issue: Database state persists between tests**
```php
use RefreshDatabase; // Add this trait to test class
```

**Issue: Cache persists between tests**
```php
protected function setUp(): void
{
    parent::setUp();
    Cache::flush();
}
```

---

## Additional Resources

- **PHPUnit Documentation**: https://phpunit.de/documentation.html
- **Laravel Testing**: https://laravel.com/docs/testing
- **Mockery**: http://docs.mockery.io/
- **Test-Driven Development**: https://martinfowler.com/bliki/TestDrivenDevelopment.html
