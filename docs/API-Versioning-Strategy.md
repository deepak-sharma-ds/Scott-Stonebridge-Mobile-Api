# API Versioning Strategy

## Overview

This document outlines the API versioning strategy for the Laravel Shopify middleware application. The strategy ensures backward compatibility while allowing for future improvements and breaking changes.

## Version Structure

### Current Versions

- **v1** (`/api/v1/*`): Current stable version
  - Fully implemented with all core features
  - Production-ready for mobile app integration
  - Maintained for backward compatibility

- **v2** (`/api/v2/*`): Future version (placeholder)
  - Reserved for future breaking changes
  - Not yet implemented
  - Will be created when breaking changes are needed

### Legacy Routes

- **Legacy** (`/api/*`): Original unversioned routes
  - Located in `routes/mobile.php`
  - Maintained for backward compatibility
  - New development should use v1 routes

## Versioning Principles

### 1. Backward Compatibility

- **v1 routes remain unchanged**: Once released, v1 API contracts are frozen
- **No breaking changes in v1**: Bug fixes and additive changes only
- **Parallel operation**: v1 and v2 can run simultaneously
- **Gradual migration**: Mobile app can migrate at their own pace

### 2. When to Create a New Version

Create a new API version when:

- **Breaking changes to request structure**: Required fields change, field types change
- **Breaking changes to response structure**: Field names change, nesting changes
- **Authentication mechanism changes**: New auth flow, token format changes
- **Major business logic changes**: Fundamental behavior changes
- **Resource identifier changes**: ID format changes (e.g., handle to numeric ID)

### 3. What NOT to Version

Apply to all versions:

- **Bug fixes**: Security and correctness fixes
- **Performance improvements**: Optimization and caching
- **Additive changes**: New optional fields, new endpoints
- **Internal refactoring**: Code organization changes
- **Documentation updates**: API docs and examples

## Version Lifecycle

### Phase 1: Development

- Create new version directory structure
- Implement new controllers, resources, requests
- Write comprehensive tests
- Document breaking changes

### Phase 2: Beta Release

- Deploy to staging environment
- Provide migration guide to mobile app team
- Collect feedback and iterate
- Fix issues and refine API

### Phase 3: Stable Release

- Deploy to production
- Announce deprecation timeline for previous version
- Provide minimum 6-month support window
- Monitor adoption and usage

### Phase 4: Deprecation

- Add deprecation warnings to old version
- Provide clear migration path
- Set end-of-life date
- Communicate timeline to stakeholders

### Phase 5: Sunset

- Remove deprecated version
- Archive documentation
- Update mobile app to use new version

## Directory Structure

```
app/
├── Http/
│   ├── Controllers/
│   │   └── Api/
│   │       ├── V1/
│   │       │   ├── ProductController.php
│   │       │   ├── CartController.php
│   │       │   ├── OrderController.php
│   │       │   └── AuthController.php
│   │       └── V2/
│   │           └── (future v2 controllers)
│   ├── Requests/
│   │   ├── V1/
│   │   │   └── (future v1-specific requests)
│   │   └── V2/
│   │       └── (future v2-specific requests)
│   └── Resources/
│       ├── V1/
│       │   └── (future v1-specific resources)
│       └── V2/
│           └── (future v2-specific resources)
routes/
├── api.php (main entry point)
├── api_v1.php (v1 routes)
├── api_v2.php (v2 routes placeholder)
└── mobile.php (legacy routes)
```

## Middleware Stack

All versioned routes include:

1. **correlation.id**: Request tracking across system
2. **currency**: Currency context handling
3. **api.logging**: Request/response logging
4. **rate.limit**: Rate limiting per IP/user
5. **shopify.auth**: Authentication (protected routes only)

## Route Naming Convention

### v1 Routes

```php
// Products
GET  /api/v1/products              -> api.v1.products.index
GET  /api/v1/products/search       -> api.v1.products.search
GET  /api/v1/products/{handle}     -> api.v1.products.show

// Cart
POST   /api/v1/cart                -> api.v1.cart.store
GET    /api/v1/cart/{cartId}       -> api.v1.cart.show
POST   /api/v1/cart/{cartId}/items -> api.v1.cart.addItem
PUT    /api/v1/cart/{cartId}/items/{lineId} -> api.v1.cart.updateItem
DELETE /api/v1/cart/{cartId}/items/{lineId} -> api.v1.cart.removeItem

// Orders (authenticated)
GET /api/v1/orders                 -> api.v1.orders.index
GET /api/v1/orders/{orderId}       -> api.v1.orders.show

// Auth
POST /api/v1/auth/login            -> api.v1.auth.login
POST /api/v1/auth/register         -> api.v1.auth.register
GET  /api/v1/auth/me               -> api.v1.auth.me (authenticated)
```

## Response Format

All versioned APIs use standardized response format:

### Success Response

```json
{
  "success": true,
  "message": "Products fetched successfully",
  "data": {
    "products": [...],
    "pagination": {
      "next_cursor": "eyJsYXN0X2lkIjo...",
      "has_more": true
    }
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
  "message": "Product not found",
  "data": {},
  "meta": {
    "correlation_id": "550e8400-e29b-41d4-a716-446655440000",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1",
    "error_code": "PRODUCT_NOT_FOUND"
  }
}
```

## Migration Guide Template

When creating a new version, provide a migration guide:

### Example: v1 to v2 Migration Guide

```markdown
# Migration Guide: v1 to v2

## Breaking Changes

### 1. Product Identifier Change
- **v1**: Uses `handle` (string) as identifier
- **v2**: Uses `id` (numeric) as identifier
- **Action**: Update all product references to use numeric IDs

### 2. Cart Response Structure
- **v1**: Flat line items array
- **v2**: Nested line items with metadata
- **Action**: Update response parsing logic

## New Features

### 1. Enhanced Filtering
- v2 adds advanced product filtering options
- See API documentation for details

### 2. Batch Operations
- v2 supports batch cart operations
- Reduces API calls for multiple items

## Deprecation Timeline

- **2025-01-01**: v2 beta release
- **2025-03-01**: v2 stable release
- **2025-09-01**: v1 deprecation warnings
- **2026-03-01**: v1 end-of-life
```

## Testing Strategy

### Version-Specific Tests

- Each version has its own test suite
- Tests ensure version-specific behavior
- Regression tests prevent breaking changes

### Cross-Version Tests

- Verify parallel operation
- Ensure shared services work correctly
- Test middleware compatibility

## Monitoring and Analytics

### Version Usage Tracking

- Log API version in all requests
- Track adoption rates per version
- Monitor error rates per version
- Identify migration blockers

### Deprecation Warnings

- Add `X-API-Deprecation` header to old versions
- Include sunset date in response
- Log deprecation warnings
- Alert on continued usage after sunset

## Best Practices

### For API Developers

1. **Never break v1 contracts**: Once released, v1 is immutable
2. **Document all changes**: Maintain comprehensive changelog
3. **Test thoroughly**: Ensure no regressions in any version
4. **Communicate early**: Give mobile team advance notice
5. **Provide examples**: Include code samples in migration guides

### For Mobile App Developers

1. **Use versioned endpoints**: Always specify version in URL
2. **Handle errors gracefully**: Check for deprecation headers
3. **Test early**: Use beta versions before stable release
4. **Plan migration**: Don't wait until last minute
5. **Report issues**: Provide feedback during beta phase

## References

- [API Documentation](./API-Documentation.md)
- [Response Format Guide](./API-Response-Format.md)
- [Authentication Guide](./API-Authentication.md)
- [Error Handling Guide](./API-Error-Handling.md)
