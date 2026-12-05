# API Documentation

## Overview

This document provides comprehensive documentation for the Laravel Shopify Middleware API. The API serves as a middleware layer between mobile applications and Shopify's Admin/Storefront GraphQL APIs.

## Base URL

```
Production: https://api.yourdomain.com
Development: http://localhost:8000
```

## API Versioning

The API uses URL-based versioning:
- **v1**: `/api/v1/*` - Current stable version
- **v2**: `/api/v2/*` - Future version (placeholder)

## Authentication

### Guest Access
Product browsing and cart management are available without authentication.

### Authenticated Access
Protected endpoints require a Shopify customer access token:

```http
Authorization: Bearer {customer_access_token}
```

## Standard Response Format

All API responses follow this standardized structure:

### Success Response
```json
{
  "success": true,
  "message": "Operation completed successfully",
  "data": {
    // Response data
  },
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
  "message": "Error description",
  "data": {},
  "meta": {
    "correlation_id": "550e8400-e29b-41d4-a716-446655440000",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1",
    "error_code": "ERROR_CODE"
  }
}
```

## HTTP Status Codes

| Status Code | Description |
|------------|-------------|
| 200 | Success |
| 201 | Created |
| 400 | Bad Request |
| 401 | Unauthorized |
| 404 | Not Found |
| 422 | Validation Error |
| 429 | Rate Limit Exceeded |
| 500 | Internal Server Error |
| 504 | Gateway Timeout |

## Headers

### Request Headers

| Header | Required | Description |
|--------|----------|-------------|
| `Content-Type` | Yes | `application/json` |
| `Accept` | Yes | `application/json` |
| `Authorization` | Conditional | Bearer token for authenticated endpoints |
| `X-Currency` | No | ISO 4217 currency code (e.g., GBP, USD, EUR) |
| `X-Correlation-ID` | No | Client-provided correlation ID for request tracking |

### Response Headers

| Header | Description |
|--------|-------------|
| `X-Correlation-ID` | Correlation ID for request tracking |
| `X-RateLimit-Limit` | Rate limit maximum requests |
| `X-RateLimit-Remaining` | Remaining requests in current window |

---

## Endpoints

## Home and Landing Endpoints

### GET /api/v1/home

Get home page data including featured products, collections, and promotional content.

**Authentication:** Required

**Example Request:**
```http
GET /api/v1/home
Authorization: Bearer shpca_...
X-Currency: GBP
```

**Response (200):**
```json
{
  "success": true,
  "message": "Home page data retrieved successfully",
  "data": {
    "featured_products": [
      {
        "id": "gid://shopify/Product/123",
        "title": "Featured Product",
        "handle": "featured-product",
        "price": "29.99",
        "currency": "GBP",
        "images": [
          {
            "url": "https://cdn.shopify.com/...",
            "alt": "Product image"
          }
        ],
        "available_for_sale": true
      }
    ],
    "collections": [
      {
        "id": "gid://shopify/Collection/456",
        "title": "Summer Collection",
        "handle": "summer-collection",
        "description": "Hot summer styles",
        "image": {
          "url": "https://cdn.shopify.com/...",
          "alt": "Collection image"
        },
        "products_count": 25
      }
    ]
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Caching:** 15 minutes TTL

**Errors:**
- `401`: Unauthorized

---

### POST /api/v1/home/subscribe

Subscribe customer to newsletter.

**Authentication:** Required

**Request:**
```json
{
  "email": "customer@example.com"
}
```

**Response (200):**
```json
{
  "success": true,
  "message": "Successfully subscribed to newsletter",
  "data": {},
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Validation Rules:**
- `email`: Required, valid email format

**Errors:**
- `401`: Unauthorized
- `422`: Validation error

---

## Authentication Endpoints

### POST /api/v1/auth/login

Authenticate a customer and receive an access token.

**Request:**
```json
{
  "email": "customer@example.com",
  "password": "password123"
}
```

**Response (200):**
```json
{
  "success": true,
  "message": "Login successful",
  "data": {
    "access_token": "shpca_...",
    "expires_at": "2025-02-20T10:30:00Z"
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Errors:**
- `401`: Invalid credentials
- `422`: Validation error

---

### POST /api/v1/auth/register

Register a new customer account.

**Request:**
```json
{
  "email": "newcustomer@example.com",
  "password": "password123",
  "first_name": "John",
  "last_name": "Doe"
}
```

**Response (201):**
```json
{
  "success": true,
  "message": "Registration successful",
  "data": {
    "access_token": "shpca_...",
    "customer": {
      "id": "gid://shopify/Customer/123",
      "email": "newcustomer@example.com",
      "first_name": "John",
      "last_name": "Doe"
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Errors:**
- `422`: Validation error or email already exists

---

### GET /api/v1/auth/me

Get current authenticated customer details.

**Authentication:** Required

**Response (200):**
```json
{
  "success": true,
  "message": "Customer retrieved successfully",
  "data": {
    "customer": {
      "id": "gid://shopify/Customer/123",
      "email": "customer@example.com",
      "first_name": "John",
      "last_name": "Doe",
      "phone": "+44 1234 567890",
      "addresses": [],
      "tags": [],
      "accepts_marketing": false,
      "created_at": "2024-01-15T10:00:00Z"
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Errors:**
- `401`: Unauthorized

---

### POST /api/v1/auth/forgot-password

Request password reset email.

**Authentication:** Not required

**Request:**
```json
{
  "email": "customer@example.com"
}
```

**Response (200):**
```json
{
  "success": true,
  "message": "Password reset email sent successfully",
  "data": {},
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Validation Rules:**
- `email`: Required, valid email format

**Rate Limiting:** Stricter limits apply (10 requests per hour per IP)

**Errors:**
- `422`: Validation error
- `429`: Rate limit exceeded

---

### POST /api/v1/auth/reset-password

Confirm password reset with token.

**Authentication:** Not required

**Request:**
```json
{
  "email": "customer@example.com",
  "reset_token": "abc123...",
  "password": "newpassword123",
  "password_confirmation": "newpassword123"
}
```

**Response (200):**
```json
{
  "success": true,
  "message": "Password reset successfully",
  "data": {
    "access_token": "shpca_...",
    "expires_at": "2025-02-20T10:30:00Z"
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Validation Rules:**
- `email`: Required, valid email format
- `reset_token`: Required
- `password`: Required, minimum 8 characters
- `password_confirmation`: Required, must match password

**Rate Limiting:** Stricter limits apply (10 requests per hour per IP)

**Errors:**
- `422`: Validation error or invalid token
- `429`: Rate limit exceeded

---

### POST /api/v1/auth/logout

Logout and invalidate access token.

**Authentication:** Required

**Request:**
```json
{}
```

**Response (200):**
```json
{
  "success": true,
  "message": "Logged out successfully",
  "data": {},
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Errors:**
- `401`: Unauthorized

---

### GET /api/v1/collections

Get all product collections/categories.

**Authentication:** Not required

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `limit` | integer | No | 20 | Number of collections per page (1-250) |
| `cursor` | string | No | null | Pagination cursor |

**Example Request:**
```http
GET /api/v1/collections?limit=10
```

**Response (200):**
```json
{
  "success": true,
  "message": "Collections retrieved successfully",
  "data": {
    "collections": [
      {
        "id": "gid://shopify/Collection/123",
        "title": "Summer Collection",
        "handle": "summer-collection",
        "description": "Hot summer styles and trends",
        "image": {
          "url": "https://cdn.shopify.com/...",
          "alt": "Collection banner"
        },
        "products_count": 45,
        "updated_at": "2025-01-15T10:00:00Z"
      }
    ],
    "pagination": {
      "next_cursor": "eyJsYXN0X2lkIjo...",
      "has_more": true
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Caching:** 30 minutes TTL

**Backward Compatibility:** Also accepts POST method with parameters in request body

---

### GET /api/v1/collections/{handle}/products

Get products in a specific collection.

**Authentication:** Not required

**Path Parameters:**
- `handle` (string, required): Collection handle

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `limit` | integer | No | 20 | Number of products per page (1-250) |
| `cursor` | string | No | null | Pagination cursor |

**Example Request:**
```http
GET /api/v1/collections/summer-collection/products?limit=20
X-Currency: GBP
```

**Response (200):**
```json
{
  "success": true,
  "message": "Collection products retrieved successfully",
  "data": {
    "collection": {
      "id": "gid://shopify/Collection/123",
      "title": "Summer Collection",
      "handle": "summer-collection"
    },
    "products": [
      {
        "id": "gid://shopify/Product/456",
        "title": "Summer Dress",
        "handle": "summer-dress",
        "price": "49.99",
        "currency": "GBP",
        "images": [
          {
            "url": "https://cdn.shopify.com/...",
            "alt": "Product image"
          }
        ],
        "variants": [
          {
            "id": "gid://shopify/ProductVariant/789",
            "title": "Small",
            "price": "49.99",
            "available_for_sale": true
          }
        ],
        "available_for_sale": true
      }
    ],
    "pagination": {
      "next_cursor": "eyJsYXN0X2lkIjo...",
      "has_more": true
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Caching:** 30 minutes TTL

**Backward Compatibility:** Also accepts POST to `/api/v1/collections/products` with `handle` in request body

**Errors:**
- `404`: Collection not found

---

### GET /api/v1/products/featured

Get featured products.

**Authentication:** Not required

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `limit` | integer | No | 10 | Number of products (1-50) |
| `cursor` | string | No | null | Pagination cursor |

**Example Request:**
```http
GET /api/v1/products/featured?limit=10
X-Currency: USD
```

**Response (200):**
```json
{
  "success": true,
  "message": "Featured products retrieved successfully",
  "data": {
    "products": [
      {
        "id": "gid://shopify/Product/123",
        "title": "Featured Product",
        "handle": "featured-product",
        "description": "Amazing featured product",
        "price": "29.99",
        "currency": "USD",
        "images": [
          {
            "url": "https://cdn.shopify.com/...",
            "alt": "Product image"
          }
        ],
        "variants": [
          {
            "id": "gid://shopify/ProductVariant/456",
            "title": "Default",
            "price": "29.99",
            "available_for_sale": true
          }
        ],
        "tags": ["featured", "bestseller"],
        "available_for_sale": true
      }
    ],
    "pagination": {
      "next_cursor": null,
      "has_more": false
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Caching:** 15 minutes TTL

**Backward Compatibility:** Also accepts POST method with parameters in request body

---

## Product Endpoints

### GET /api/v1/products

Get a paginated list of products.

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `limit` | integer | No | 20 | Number of products per page (1-250) |
| `cursor` | string | No | null | Pagination cursor |
| `tag` | string | No | null | Filter by product tag |

**Example Request:**
```http
GET /api/v1/products?limit=10&tag=featured
X-Currency: GBP
```

**Response (200):**
```json
{
  "success": true,
  "message": "Products retrieved successfully",
  "data": {
    "products": [
      {
        "id": "gid://shopify/Product/123",
        "title": "Example Product",
        "handle": "example-product",
        "description": "Product description",
        "vendor": "Vendor Name",
        "product_type": "Type",
        "tags": ["featured", "new"],
        "available_for_sale": true,
        "images": [
          {
            "url": "https://cdn.shopify.com/...",
            "alt": "Product image"
          }
        ],
        "variants": [
          {
            "id": "gid://shopify/ProductVariant/456",
            "title": "Default Title",
            "price": "29.99",
            "currency": "GBP",
            "available_for_sale": true,
            "sku": "PROD-001"
          }
        ],
        "options": [],
        "published_at": "2024-01-15T10:00:00Z",
        "updated_at": "2024-01-20T15:30:00Z"
      }
    ],
    "pagination": {
      "next_cursor": "eyJsYXN0X2lkIjo...",
      "has_more": true
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

---

### GET /api/v1/products/{handle}

Get a single product by handle.

**Path Parameters:**
- `handle` (string, required): Product handle

**Example Request:**
```http
GET /api/v1/products/example-product
X-Currency: USD
```

**Response (200):**
```json
{
  "success": true,
  "message": "Product retrieved successfully",
  "data": {
    "product": {
      "id": "gid://shopify/Product/123",
      "title": "Example Product",
      "handle": "example-product",
      // ... full product details
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Errors:**
- `404`: Product not found

---

### GET /api/v1/products/search

Search for products.

**Query Parameters:**

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `query` | string | Yes | Search query |
| `limit` | integer | No | Number of results (default: 20) |
| `cursor` | string | No | Pagination cursor |

**Example Request:**
```http
GET /api/v1/products/search?query=blue+shirt&limit=10
```

**Response (200):**
```json
{
  "success": true,
  "message": "Search completed successfully",
  "data": {
    "products": [
      // Array of matching products
    ],
    "pagination": {
      "next_cursor": "...",
      "has_more": true
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

---

## Cart Endpoints

### POST /api/v1/cart

Create a new cart (guest or authenticated).

**Authentication:** Optional

**Request (Empty for guest cart):**
```json
{}
```

**Response (201):**
```json
{
  "success": true,
  "message": "Cart created successfully",
  "data": {
    "cart": {
      "id": "gid://shopify/Cart/abc123",
      "checkout_url": "https://store.myshopify.com/cart/c/abc123",
      "line_items": [],
      "subtotal": "0.00",
      "total": "0.00",
      "currency": "GBP",
      "total_items": 0,
      "unique_items": 0,
      "buyer_identity": null,
      "created_at": "2025-01-20T10:30:00Z",
      "updated_at": "2025-01-20T10:30:00Z"
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

---

### GET /api/v1/cart/{cartId}

Get cart details by ID.

**Path Parameters:**
- `cartId` (string, required): Cart ID

**Response (200):**
```json
{
  "success": true,
  "message": "Cart retrieved successfully",
  "data": {
    "cart": {
      "id": "gid://shopify/Cart/abc123",
      "line_items": [
        {
          "id": "gid://shopify/CartLine/xyz789",
          "quantity": 2,
          "merchandise": {
            "id": "gid://shopify/ProductVariant/456",
            "title": "Product Title - Variant",
            "price": "29.99",
            "currency": "GBP",
            "product": {
              "title": "Product Title",
              "handle": "product-handle"
            }
          },
          "cost": {
            "subtotal": "59.98",
            "total": "59.98"
          }
        }
      ],
      "subtotal": "59.98",
      "total": "59.98",
      "currency": "GBP",
      "total_items": 2,
      "unique_items": 1,
      "checkout_url": "https://store.myshopify.com/cart/c/abc123",
      "created_at": "2025-01-20T10:30:00Z",
      "updated_at": "2025-01-20T10:35:00Z"
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Errors:**
- `404`: Cart not found

---

### POST /api/v1/cart/{cartId}/items

Add an item to the cart.

**Path Parameters:**
- `cartId` (string, required): Cart ID

**Request:**
```json
{
  "variant_id": "gid://shopify/ProductVariant/456",
  "quantity": 2
}
```

**Response (200):**
```json
{
  "success": true,
  "message": "Item added to cart",
  "data": {
    "cart": {
      // Updated cart details
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Errors:**
- `404`: Cart not found
- `422`: Validation error

---

### PATCH /api/v1/cart/{cartId}/items/{lineId}

Update cart item quantity.

**Path Parameters:**
- `cartId` (string, required): Cart ID
- `lineId` (string, required): Line item ID

**Request:**
```json
{
  "quantity": 3
}
```

**Response (200):**
```json
{
  "success": true,
  "message": "Cart item updated",
  "data": {
    "cart": {
      // Updated cart details
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Errors:**
- `404`: Cart or line item not found
- `422`: Validation error

---

### DELETE /api/v1/cart/{cartId}/items/{lineId}

Remove an item from the cart.

**Path Parameters:**
- `cartId` (string, required): Cart ID
- `lineId` (string, required): Line item ID

**Response (200):**
```json
{
  "success": true,
  "message": "Item removed from cart",
  "data": {
    "cart": {
      // Updated cart details
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Errors:**
- `404`: Cart or line item not found

---

### PUT /api/v1/cart/{cartId}/buyer

Update cart buyer identity (associate cart with customer email).

**Authentication:** Required

**Path Parameters:**
- `cartId` (string, required): Cart ID

**Request:**
```json
{
  "email": "customer@example.com"
}
```

**Response (200):**
```json
{
  "success": true,
  "message": "Cart buyer identity updated successfully",
  "data": {
    "cart": {
      "id": "gid://shopify/Cart/abc123",
      "buyer_identity": {
        "email": "customer@example.com"
      },
      "line_items": [],
      "subtotal": "0.00",
      "total": "0.00",
      "currency": "GBP",
      "checkout_url": "https://store.myshopify.com/cart/c/abc123"
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Validation Rules:**
- `email`: Required, valid email format

**Errors:**
- `401`: Unauthorized
- `404`: Cart not found
- `422`: Validation error

---

## Profile Management Endpoints

### GET /api/v1/profile

Get customer profile including addresses.

**Authentication:** Required

**Example Request:**
```http
GET /api/v1/profile
Authorization: Bearer shpca_...
```

**Response (200):**
```json
{
  "success": true,
  "message": "Profile retrieved successfully",
  "data": {
    "profile": {
      "id": "gid://shopify/Customer/123",
      "email": "customer@example.com",
      "first_name": "John",
      "last_name": "Doe",
      "phone": "+44 1234 567890",
      "accepts_marketing": true,
      "addresses": [
        {
          "id": "gid://shopify/MailingAddress/456",
          "first_name": "John",
          "last_name": "Doe",
          "address1": "123 Main Street",
          "address2": "Apt 4B",
          "city": "London",
          "province": "Greater London",
          "country": "United Kingdom",
          "zip": "SW1A 1AA",
          "phone": "+44 1234 567890",
          "is_default": true
        }
      ],
      "created_at": "2024-01-15T10:00:00Z",
      "updated_at": "2025-01-20T10:30:00Z"
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Errors:**
- `401`: Unauthorized

---

### PUT /api/v1/profile

Update customer profile.

**Authentication:** Required

**Request:**
```json
{
  "first_name": "John",
  "last_name": "Doe",
  "phone": "+44 1234 567890",
  "accepts_marketing": true
}
```

**Response (200):**
```json
{
  "success": true,
  "message": "Profile updated successfully",
  "data": {
    "profile": {
      "id": "gid://shopify/Customer/123",
      "email": "customer@example.com",
      "first_name": "John",
      "last_name": "Doe",
      "phone": "+44 1234 567890",
      "accepts_marketing": true,
      "addresses": [],
      "updated_at": "2025-01-20T10:30:00Z"
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Validation Rules:**
- `first_name`: Optional, string, max 255 characters
- `last_name`: Optional, string, max 255 characters
- `phone`: Optional, valid phone format
- `accepts_marketing`: Optional, boolean

**Errors:**
- `401`: Unauthorized
- `422`: Validation error

---

### POST /api/v1/profile/addresses

Add a new address to customer profile.

**Authentication:** Required

**Request:**
```json
{
  "first_name": "John",
  "last_name": "Doe",
  "address1": "123 Main Street",
  "address2": "Apt 4B",
  "city": "London",
  "province": "Greater London",
  "country": "United Kingdom",
  "zip": "SW1A 1AA",
  "phone": "+44 1234 567890"
}
```

**Response (200):**
```json
{
  "success": true,
  "message": "Address added successfully",
  "data": {
    "profile": {
      "id": "gid://shopify/Customer/123",
      "email": "customer@example.com",
      "addresses": [
        {
          "id": "gid://shopify/MailingAddress/789",
          "first_name": "John",
          "last_name": "Doe",
          "address1": "123 Main Street",
          "address2": "Apt 4B",
          "city": "London",
          "province": "Greater London",
          "country": "United Kingdom",
          "zip": "SW1A 1AA",
          "phone": "+44 1234 567890",
          "is_default": false
        }
      ]
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Validation Rules:**
- `address1`: Required, string, max 255 characters
- `address2`: Optional, string, max 255 characters
- `city`: Required, string, max 255 characters
- `province`: Optional, string, max 255 characters
- `country`: Required, string, max 255 characters
- `zip`: Required, string, max 50 characters
- `phone`: Optional, valid phone format
- `first_name`: Optional, string, max 255 characters
- `last_name`: Optional, string, max 255 characters

**Errors:**
- `401`: Unauthorized
- `422`: Validation error

---

### PUT /api/v1/profile/addresses/{id}

Update an existing address.

**Authentication:** Required

**Path Parameters:**
- `id` (string, required): Address ID (Shopify global ID)

**Request:**
```json
{
  "first_name": "John",
  "last_name": "Doe",
  "address1": "456 New Street",
  "city": "Manchester",
  "country": "United Kingdom",
  "zip": "M1 1AA"
}
```

**Response (200):**
```json
{
  "success": true,
  "message": "Address updated successfully",
  "data": {
    "profile": {
      "id": "gid://shopify/Customer/123",
      "addresses": [
        {
          "id": "gid://shopify/MailingAddress/789",
          "address1": "456 New Street",
          "city": "Manchester",
          "country": "United Kingdom",
          "zip": "M1 1AA"
        }
      ]
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Validation Rules:** Same as POST /api/v1/profile/addresses

**Errors:**
- `401`: Unauthorized
- `404`: Address not found
- `422`: Validation error

---

### DELETE /api/v1/profile/addresses/{id}

Delete an address from customer profile.

**Authentication:** Required

**Path Parameters:**
- `id` (string, required): Address ID (Shopify global ID)

**Response (200):**
```json
{
  "success": true,
  "message": "Address deleted successfully",
  "data": {},
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Errors:**
- `401`: Unauthorized
- `404`: Address not found

---

## Wishlist Endpoints

### GET /api/v1/wishlist

Get customer's wishlist.

**Authentication:** Required

**Example Request:**
```http
GET /api/v1/wishlist
Authorization: Bearer shpca_...
X-Currency: GBP
```

**Response (200):**
```json
{
  "success": true,
  "message": "Wishlist retrieved successfully",
  "data": {
    "wishlist": {
      "customer_id": "gid://shopify/Customer/123",
      "total_items": 3,
      "items": [
        {
          "product_id": "gid://shopify/Product/456",
          "title": "Wishlist Product",
          "handle": "wishlist-product",
          "price": "39.99",
          "currency": "GBP",
          "images": [
            {
              "url": "https://cdn.shopify.com/...",
              "alt": "Product image"
            }
          ],
          "available_for_sale": true,
          "added_at": "2025-01-15T10:00:00Z"
        }
      ]
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Caching:** 5 minutes TTL

**Errors:**
- `401`: Unauthorized

---

### POST /api/v1/wishlist/items

Add a product to wishlist.

**Authentication:** Required

**Request:**
```json
{
  "product_id": "gid://shopify/Product/456"
}
```

**Response (200):**
```json
{
  "success": true,
  "message": "Product added to wishlist",
  "data": {
    "wishlist": {
      "customer_id": "gid://shopify/Customer/123",
      "total_items": 4,
      "items": [
        // Updated wishlist items
      ]
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Validation Rules:**
- `product_id`: Required, valid Shopify product ID

**Behavior:**
- Prevents duplicate products (returns existing wishlist if already added)
- Validates product existence before adding
- Invalidates wishlist cache

**Errors:**
- `401`: Unauthorized
- `404`: Product not found
- `422`: Validation error

---

### DELETE /api/v1/wishlist/items/{productId}

Remove a product from wishlist.

**Authentication:** Required

**Path Parameters:**
- `productId` (string, required): Product ID (Shopify global ID)

**Response (200):**
```json
{
  "success": true,
  "message": "Product removed from wishlist",
  "data": {
    "wishlist": {
      "customer_id": "gid://shopify/Customer/123",
      "total_items": 2,
      "items": [
        // Updated wishlist items
      ]
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Errors:**
- `401`: Unauthorized

---

## Content and CMS Endpoints

### GET /api/v1/pages/{handle}

Get page content by handle.

**Authentication:** Not required

**Path Parameters:**
- `handle` (string, required): Page handle

**Example Request:**
```http
GET /api/v1/pages/about-us
```

**Response (200):**
```json
{
  "success": true,
  "message": "Page retrieved successfully",
  "data": {
    "page": {
      "id": "gid://shopify/Page/123",
      "title": "About Us",
      "handle": "about-us",
      "body": "<p>Welcome to our store...</p>",
      "body_html": "<p>Welcome to our store...</p>",
      "created_at": "2024-01-01T10:00:00Z",
      "updated_at": "2025-01-15T10:00:00Z"
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Caching:** 1 hour TTL

**Backward Compatibility:** Also accepts POST to `/api/v1/pages/details` with `handle` in request body

**Errors:**
- `404`: Page not found

---

### GET /api/v1/policies/{type}

Get policy page by type.

**Authentication:** Not required

**Path Parameters:**
- `type` (string, required): Policy type (`privacy`, `refund`, `shipping`, `terms`)

**Example Request:**
```http
GET /api/v1/policies/privacy
```

**Response (200):**
```json
{
  "success": true,
  "message": "Policy retrieved successfully",
  "data": {
    "policy": {
      "id": "gid://shopify/ShopPolicy/123",
      "title": "Privacy Policy",
      "type": "privacy",
      "body": "<p>Your privacy is important...</p>",
      "body_html": "<p>Your privacy is important...</p>",
      "url": "https://store.myshopify.com/policies/privacy-policy",
      "updated_at": "2025-01-01T10:00:00Z"
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Caching:** 1 hour TTL

**Backward Compatibility:** Also accepts POST to `/api/v1/policies/details` with `type` in request body

**Errors:**
- `404`: Policy not found
- `422`: Invalid policy type

---

### GET /api/v1/blogs

Get list of blogs.

**Authentication:** Not required

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `limit` | integer | No | 10 | Number of blogs (1-50) |
| `cursor` | string | No | null | Pagination cursor |

**Example Request:**
```http
GET /api/v1/blogs?limit=10
```

**Response (200):**
```json
{
  "success": true,
  "message": "Blogs retrieved successfully",
  "data": {
    "blogs": [
      {
        "id": "gid://shopify/Blog/123",
        "title": "News & Updates",
        "handle": "news",
        "url": "https://store.myshopify.com/blogs/news"
      }
    ],
    "pagination": {
      "next_cursor": null,
      "has_more": false
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Caching:** 30 minutes TTL

**Backward Compatibility:** Also accepts POST to `/api/v1/blogs/details` with parameters in request body

---

### GET /api/v1/blogs/{blogHandle}/articles

Get articles from a blog.

**Authentication:** Not required

**Path Parameters:**
- `blogHandle` (string, required): Blog handle

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `limit` | integer | No | 10 | Number of articles (1-50) |
| `cursor` | string | No | null | Pagination cursor |

**Example Request:**
```http
GET /api/v1/blogs/news/articles?limit=10
```

**Response (200):**
```json
{
  "success": true,
  "message": "Articles retrieved successfully",
  "data": {
    "articles": [
      {
        "id": "gid://shopify/Article/456",
        "title": "Summer Sale Announcement",
        "handle": "summer-sale-announcement",
        "excerpt": "Get ready for amazing summer deals...",
        "content": "<p>Full article content...</p>",
        "content_html": "<p>Full article content...</p>",
        "image": {
          "url": "https://cdn.shopify.com/...",
          "alt": "Article image"
        },
        "author": {
          "name": "John Doe",
          "email": "john@example.com"
        },
        "tags": ["sale", "summer"],
        "published_at": "2025-01-15T10:00:00Z",
        "url": "https://store.myshopify.com/blogs/news/summer-sale-announcement"
      }
    ],
    "pagination": {
      "next_cursor": "eyJsYXN0X2lkIjo...",
      "has_more": true
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Caching:** 30 minutes TTL

**Errors:**
- `404`: Blog not found

---

### GET /api/v1/blogs/{blogHandle}/articles/{articleHandle}

Get a single article.

**Authentication:** Not required

**Path Parameters:**
- `blogHandle` (string, required): Blog handle
- `articleHandle` (string, required): Article handle

**Example Request:**
```http
GET /api/v1/blogs/news/articles/summer-sale-announcement
```

**Response (200):**
```json
{
  "success": true,
  "message": "Article retrieved successfully",
  "data": {
    "article": {
      "id": "gid://shopify/Article/456",
      "title": "Summer Sale Announcement",
      "handle": "summer-sale-announcement",
      "excerpt": "Get ready for amazing summer deals...",
      "content": "<p>Full article content...</p>",
      "content_html": "<p>Full article content...</p>",
      "image": {
        "url": "https://cdn.shopify.com/...",
        "alt": "Article image"
      },
      "author": {
        "name": "John Doe",
        "email": "john@example.com"
      },
      "tags": ["sale", "summer"],
      "published_at": "2025-01-15T10:00:00Z",
      "updated_at": "2025-01-16T10:00:00Z",
      "url": "https://store.myshopify.com/blogs/news/summer-sale-announcement"
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Caching:** 30 minutes TTL

**Backward Compatibility:** Also accepts POST to `/api/v1/blogs/article` with `blog_handle` and `article_handle` in request body

**Errors:**
- `404`: Blog or article not found

---

### POST /api/v1/resolve

Resolve a Shopify URL to its resource type.

**Authentication:** Not required

**Request:**
```json
{
  "url": "https://store.myshopify.com/products/example-product"
}
```

**Response (200):**
```json
{
  "success": true,
  "message": "URL resolved successfully",
  "data": {
    "resource_type": "product",
    "resource_id": "gid://shopify/Product/123",
    "handle": "example-product",
    "url": "https://store.myshopify.com/products/example-product"
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Supported Resource Types:**
- `product`
- `collection`
- `page`
- `article`

**Validation Rules:**
- `url`: Required, valid URL format

**Errors:**
- `404`: URL could not be resolved
- `422`: Validation error

---

## Contact Endpoint

### POST /api/v1/contact

Submit a contact form inquiry.

**Authentication:** Not required

**Request:**
```json
{
  "name": "John Doe",
  "email": "customer@example.com",
  "subject": "Product Inquiry",
  "message": "I have a question about your products...",
  "phone": "+44 1234 567890"
}
```

**Response (200):**
```json
{
  "success": true,
  "message": "Contact form submitted successfully",
  "data": {},
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Validation Rules:**
- `name`: Required, string, max 255 characters
- `email`: Required, valid email format
- `subject`: Optional, string, max 255 characters
- `message`: Required, string, minimum 10 characters
- `phone`: Optional, valid phone format

**Rate Limiting:** Stricter limits apply (5 requests per hour per IP)

**Security:**
- Input is sanitized to prevent XSS attacks
- Email notification sent to store admin
- Optionally stored in customer metafields

**Errors:**
- `422`: Validation error
- `429`: Rate limit exceeded

---

## Order Endpoints

### GET /api/v1/orders

Get customer orders.

**Authentication:** Required

**Query Parameters:**

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `limit` | integer | No | Number of orders (default: 20) |
| `cursor` | string | No | Pagination cursor |

**Response (200):**
```json
{
  "success": true,
  "message": "Orders retrieved successfully",
  "data": {
    "orders": [
      {
        "id": "gid://shopify/Order/123",
        "order_number": "1001",
        "name": "#1001",
        "email": "customer@example.com",
        "total_price": "99.99",
        "currency": "GBP",
        "financial_status": "paid",
        "fulfillment_status": "fulfilled",
        "line_items": [
          {
            "id": "gid://shopify/LineItem/456",
            "title": "Product Title",
            "quantity": 2,
            "price": "49.99",
            "variant_title": "Size: M"
          }
        ],
        "created_at": "2025-01-15T10:00:00Z",
        "updated_at": "2025-01-15T11:00:00Z"
      }
    ],
    "pagination": {
      "next_cursor": "...",
      "has_more": false
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Errors:**
- `401`: Unauthorized

---

### GET /api/v1/orders/{orderId}

Get order details by ID.

**Authentication:** Required

**Path Parameters:**
- `orderId` (string, required): Order ID

**Response (200):**
```json
{
  "success": true,
  "message": "Order retrieved successfully",
  "data": {
    "order": {
      "id": "gid://shopify/Order/123",
      // Full order details
    }
  },
  "meta": {
    "correlation_id": "...",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Errors:**
- `401`: Unauthorized
- `404`: Order not found

---

## Multi-Currency Support

The API supports multiple currencies through the `X-Currency` header:

```http
X-Currency: GBP
```

**Supported Currencies:**
- GBP (British Pound)
- USD (US Dollar)
- EUR (Euro)
- (Additional currencies as configured in Shopify)

**Behavior:**
- All monetary amounts in responses will be in the requested currency
- If no currency is specified, the default store currency is used
- Currency-specific responses are cached separately

---

## Rate Limiting

The API implements rate limiting to ensure fair usage:

- **Default Limit:** 60 requests per minute per IP address
- **Contact Form:** 5 requests per hour per IP address (stricter)
- **Password Reset:** 10 requests per hour per IP address (stricter)
- **Headers:** Rate limit information is included in response headers
- **Exceeded:** Returns `429 Too Many Requests` with retry information

**Rate Limit Headers:**
```http
X-RateLimit-Limit: 60
X-RateLimit-Remaining: 45
X-RateLimit-Reset: 1642680000
```

---

## Error Codes

| Error Code | Description |
|-----------|-------------|
| `AUTH_FAILED` | Authentication failed |
| `NOT_FOUND` | Resource not found |
| `VALIDATION_ERROR` | Request validation failed |
| `RATE_LIMIT` | Rate limit exceeded |
| `API_ERROR` | External API error |
| `TIMEOUT` | Request timeout |
| `PRODUCT_NOT_FOUND` | Product not found |
| `CART_NOT_FOUND` | Cart not found |
| `ORDER_NOT_FOUND` | Order not found |
| `COLLECTION_NOT_FOUND` | Collection not found |
| `PAGE_NOT_FOUND` | Page not found |
| `BLOG_NOT_FOUND` | Blog not found |
| `ARTICLE_NOT_FOUND` | Article not found |
| `ADDRESS_NOT_FOUND` | Address not found |
| `INVALID_POLICY_TYPE` | Invalid policy type |
| `INVALID_RESET_TOKEN` | Invalid password reset token |

---

## Correlation IDs

Every request is assigned a correlation ID for tracking:

- **Client-Provided:** Include `X-Correlation-ID` header in request
- **Server-Generated:** If not provided, server generates UUID
- **Response:** Correlation ID is included in response meta
- **Logging:** All logs include correlation ID for debugging

---

## Caching

The API implements intelligent caching:

- **Home Page Data:** 15 minutes TTL
- **Product Data:** 15 minutes TTL
- **Collection Data:** 30 minutes TTL
- **Featured Products:** 15 minutes TTL
- **Page Content:** 1 hour TTL
- **Blog Content:** 30 minutes TTL
- **Wishlist Data:** 5 minutes TTL
- **Currency Data:** 24 hours TTL
- **Cart Data:** 1 hour TTL

**Cache Behavior:**
- GET requests are cached
- Authenticated requests may skip caching for user-specific data
- Currency-specific caching with tags
- Cache invalidation on relevant webhook events
- Wishlist cache invalidated on add/remove operations

---

## Best Practices

### 1. Always Include Currency Header
```http
X-Currency: GBP
```

### 2. Use Correlation IDs for Debugging
```http
X-Correlation-ID: your-unique-id
```

### 3. Handle Pagination
```javascript
let cursor = null;
do {
  const response = await fetch(`/api/v1/products?limit=50&cursor=${cursor}`);
  const data = await response.json();
  // Process data.data.products
  cursor = data.data.pagination.next_cursor;
} while (cursor);
```

### 4. Implement Retry Logic
```javascript
async function fetchWithRetry(url, options, maxRetries = 3) {
  for (let i = 0; i < maxRetries; i++) {
    try {
      const response = await fetch(url, options);
      if (response.status === 429) {
        // Rate limited, wait and retry
        await new Promise(resolve => setTimeout(resolve, 1000 * (i + 1)));
        continue;
      }
      return response;
    } catch (error) {
      if (i === maxRetries - 1) throw error;
    }
  }
}
```

### 5. Store Cart ID Locally
```javascript
// Guest cart
const cartId = localStorage.getItem('cartId');
if (!cartId) {
  const response = await fetch('/api/v1/cart', { method: 'POST' });
  const data = await response.json();
  localStorage.setItem('cartId', data.data.cart.id);
}
```

---

## Deprecated POST Methods (Backward Compatibility)

For backward compatibility with existing mobile applications, the following POST methods are supported but deprecated. New integrations should use the recommended GET methods instead.

### Deprecated Product Discovery Endpoints

#### POST /api/v1/collections
**Status:** Deprecated  
**Recommended Alternative:** GET /api/v1/collections

Accepts the same parameters as GET method in request body:
```json
{
  "limit": 20,
  "cursor": "eyJsYXN0X2lkIjo..."
}
```

---

#### POST /api/v1/collections/products
**Status:** Deprecated  
**Recommended Alternative:** GET /api/v1/collections/{handle}/products

Accepts collection handle and pagination parameters in request body:
```json
{
  "handle": "summer-collection",
  "limit": 20,
  "cursor": "eyJsYXN0X2lkIjo..."
}
```

---

#### POST /api/v1/products/featured
**Status:** Deprecated  
**Recommended Alternative:** GET /api/v1/products/featured

Accepts the same parameters as GET method in request body:
```json
{
  "limit": 10,
  "cursor": null
}
```

---

### Deprecated Content/CMS Endpoints

#### POST /api/v1/pages/details
**Status:** Deprecated  
**Recommended Alternative:** GET /api/v1/pages/{handle}

Accepts page handle in request body:
```json
{
  "handle": "about-us"
}
```

---

#### POST /api/v1/policies/details
**Status:** Deprecated  
**Recommended Alternative:** GET /api/v1/policies/{type}

Accepts policy type in request body:
```json
{
  "type": "privacy"
}
```

---

#### POST /api/v1/blogs/details
**Status:** Deprecated  
**Recommended Alternative:** GET /api/v1/blogs

Accepts pagination parameters in request body:
```json
{
  "limit": 10,
  "cursor": null
}
```

---

#### POST /api/v1/blogs/article
**Status:** Deprecated  
**Recommended Alternative:** GET /api/v1/blogs/{blogHandle}/articles/{articleHandle}

Accepts blog and article handles in request body:
```json
{
  "blog_handle": "news",
  "article_handle": "summer-sale-announcement"
}
```

---

### Migration Notes

**For Mobile App Developers:**

1. **Response Format:** All deprecated POST methods return identical response structures to their GET counterparts
2. **Validation Rules:** Validation rules remain the same between POST and GET methods
3. **Caching:** Both POST and GET methods use the same caching strategy
4. **Monitoring:** Usage of deprecated POST methods is logged for monitoring purposes
5. **Timeline:** Deprecated methods will be supported for at least 12 months to allow migration time
6. **Migration Path:** Update your mobile app to use GET methods with query parameters instead of POST with body parameters

**Example Migration:**

Before (Deprecated):
```javascript
fetch('/api/v1/collections/products', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({
    handle: 'summer-collection',
    limit: 20
  })
})
```

After (Recommended):
```javascript
fetch('/api/v1/collections/summer-collection/products?limit=20', {
  method: 'GET',
  headers: { 'Content-Type': 'application/json' }
})
```

---

## Support

For API support and questions:
- Email: api-support@yourdomain.com
- Documentation: https://docs.yourdomain.com
- Status Page: https://status.yourdomain.com
