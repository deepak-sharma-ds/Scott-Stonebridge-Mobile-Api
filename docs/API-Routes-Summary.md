# API Routes Summary

## Overview

This document provides a quick reference for all API routes in the Laravel Shopify middleware application.

## Version 1 Routes (`/api/v1/*`)

All v1 routes include the following middleware stack:
- `correlation.id` - Request tracking
- `currency` - Currency context handling
- `api.logging` - Request/response logging
- `rate.limit` - Rate limiting

### Public Routes (No Authentication)

#### Products

| Method | Endpoint | Controller | Description |
|--------|----------|------------|-------------|
| GET | `/api/v1/products` | ProductController@index | List all products with pagination |
| GET | `/api/v1/products/search` | ProductController@search | Search products by query |
| GET | `/api/v1/products/{handle}` | ProductController@show | Get product details by handle |

#### Authentication

| Method | Endpoint | Controller | Description |
|--------|----------|------------|-------------|
| POST | `/api/v1/auth/login` | AuthController@login | Customer login |
| POST | `/api/v1/auth/register` | AuthController@register | Customer registration |

#### Cart (Guest & Authenticated)

| Method | Endpoint | Controller | Description |
|--------|----------|------------|-------------|
| POST | `/api/v1/cart` | CartController@store | Create a new cart |
| GET | `/api/v1/cart/{cartId}` | CartController@show | Get cart details |
| POST | `/api/v1/cart/{cartId}/items` | CartController@addItem | Add item to cart |
| PUT | `/api/v1/cart/{cartId}/items/{lineId}` | CartController@updateItem | Update cart item quantity |
| DELETE | `/api/v1/cart/{cartId}/items/{lineId}` | CartController@removeItem | Remove item from cart |

### Protected Routes (Authentication Required)

Additional middleware: `shopify.auth`

#### Authentication

| Method | Endpoint | Controller | Description |
|--------|----------|------------|-------------|
| GET | `/api/v1/auth/me` | AuthController@me | Get current customer details |

#### Orders

| Method | Endpoint | Controller | Description |
|--------|----------|------------|-------------|
| GET | `/api/v1/orders` | OrderController@index | List customer orders |
| GET | `/api/v1/orders/{orderId}` | OrderController@show | Get order details |

## Version 2 Routes (`/api/v2/*`)

Currently a placeholder for future expansion. Returns 501 Not Implemented.

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/v2/` | Placeholder endpoint |

## Legacy Routes (`/api/*`)

Located in `routes/mobile.php`. Maintained for backward compatibility.

**Note**: New development should use versioned routes (`/api/v1/*`).

## Route Naming Convention

All v1 routes follow the pattern: `api.v1.{resource}.{action}`

Examples:
- `api.v1.products.index`
- `api.v1.cart.addItem`
- `api.v1.orders.show`

## Middleware Groups

### Standard API Middleware (All Routes)

```php
[
    'correlation.id',  // Adds X-Correlation-ID header
    'currency',        // Extracts currency from request
    'api.logging',     // Logs request/response
    'rate.limit',      // Rate limiting per IP/user
]
```

### Protected Route Middleware (Authenticated Routes)

```php
[
    'correlation.id',
    'currency',
    'api.logging',
    'rate.limit',
    'shopify.auth',    // Validates Shopify customer access token
]
```

## Testing Routes

### List all v1 routes
```bash
php artisan route:list --path=api/v1
```

### List all v2 routes
```bash
php artisan route:list --path=api/v2
```

### List all routes
```bash
php artisan route:list
```

## Request/Response Format

All versioned API endpoints follow the standardized format:

### Request Headers

```
Content-Type: application/json
Accept: application/json
X-Currency: GBP (optional, defaults to GBP)
X-Correlation-ID: uuid (optional, auto-generated if not provided)
Authorization: Bearer {access_token} (for protected routes)
```

### Success Response

```json
{
  "success": true,
  "message": "Operation successful",
  "data": { ... },
  "meta": {
    "correlation_id": "550e8400-e29b-41d4-a716-446655440000",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

### Error Response

```json
{
  "success": false,
  "message": "Error message",
  "data": {},
  "meta": {
    "correlation_id": "550e8400-e29b-41d4-a716-446655440000",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1",
    "error_code": "ERROR_CODE"
  }
}
```

## Related Documentation

- [API Versioning Strategy](./API-Versioning-Strategy.md)
- [API Response Format](./API-Response-Format.md)
- [Authentication Guide](./API-Authentication.md)
- [Error Handling Guide](./API-Error-Handling.md)
