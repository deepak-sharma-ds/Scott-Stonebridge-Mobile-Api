# Shopify Theme Template API Documentation

## Overview

The Theme Template API provides access to Shopify theme templates for dynamic content rendering in mobile applications. This API follows the established architecture patterns with service layer, DTOs, resources, and intelligent caching.

## Architecture

### Components

1. **Controller**: `App\Http\Controllers\Api\V1\ThemeController`
2. **Service**: `App\Services\Shopify\ThemeService`
3. **Service Interface**: `App\Contracts\Services\ThemeServiceInterface`
4. **DTO**: `App\DTOs\Theme\ThemeTemplateDTO`
5. **Resource**: `App\Http\Resources\Theme\ThemeTemplateResource`
6. **GraphQL Queries**: `app/GraphQL/storefront/theme/`

### Caching Strategy

- **Cache TTL**: 1 hour (3600 seconds)
- **Cache Keys**: Generated using `ShopifyCacheStrategy`
- **Cache Tags**: `['theme_templates']`, `['theme_template', {handle}]`
- **Fallback**: Automatic fallback to API on cache miss

## API Endpoints

### 1. List Theme Templates

**Endpoint**: `GET /api/v1/theme/templates`

**Description**: Retrieves a paginated list of theme templates.

**Authentication**: Not required (Public)

**Query Parameters**:
- `limit` (integer, optional): Number of templates to retrieve (default: 10)
- `cursor` (string, optional): Pagination cursor for next page

**Response**:
```json
{
  "success": true,
  "message": "Theme templates retrieved successfully",
  "data": [
    {
      "id": "gid://shopify/OnlineStoreTheme/123456789",
      "handle": "product.custom",
      "type": "product",
      "name": "Custom Product Template",
      "suffix": "custom",
      "sections": {
        "main": {
          "type": "product-template",
          "settings": {}
        }
      },
      "settings": {
        "show_vendor": true,
        "show_share_buttons": true
      },
      "metadata": null,
      "created_at": "2024-01-15T10:30:00Z",
      "updated_at": "2024-02-20T14:45:00Z"
    }
  ],
  "pagination": {
    "has_next": true,
    "next_cursor": "eyJsYXN0X2lkIjo..."
  },
  "meta": {
    "correlation_id": "abc123-def456-ghi789",
    "timestamp": "2024-02-26T12:00:00Z"
  }
}
```

**Example Request**:
```bash
curl -X GET "https://your-domain.com/api/v1/theme/templates?limit=10" \
  -H "Accept: application/json" \
  -H "X-Currency: USD"
```

---

### 2. Get Theme Template by Handle

**Endpoint**: `GET /api/v1/theme/templates/{handle}`

**Description**: Retrieves a specific theme template by its handle.

**Authentication**: Not required (Public)

**Path Parameters**:
- `handle` (string, required): Template handle (e.g., "product.custom", "collection.featured")

**Response**:
```json
{
  "success": true,
  "message": "Theme template retrieved successfully",
  "data": {
    "id": "gid://shopify/OnlineStoreTheme/123456789",
    "handle": "product.custom",
    "type": "product",
    "name": "Custom Product Template",
    "suffix": "custom",
    "sections": {
      "main": {
        "type": "product-template",
        "settings": {
          "show_vendor": true
        }
      },
      "related-products": {
        "type": "related-products",
        "settings": {
          "limit": 4
        }
      }
    },
    "settings": {
      "show_vendor": true,
      "show_share_buttons": true,
      "enable_zoom": true
    },
    "metadata": {
      "description": "Custom product template with enhanced features"
    },
    "created_at": "2024-01-15T10:30:00Z",
    "updated_at": "2024-02-20T14:45:00Z"
  },
  "meta": {
    "correlation_id": "abc123-def456-ghi789",
    "timestamp": "2024-02-26T12:00:00Z"
  }
}
```

**Example Request**:
```bash
curl -X GET "https://your-domain.com/api/v1/theme/templates/product.custom" \
  -H "Accept: application/json" \
  -H "X-Currency: USD"
```

**Error Responses**:

404 Not Found:
```json
{
  "success": false,
  "message": "Theme template not found",
  "errors": [],
  "meta": {
    "correlation_id": "abc123-def456-ghi789",
    "timestamp": "2024-02-26T12:00:00Z"
  }
}
```

---

### 3. Get Theme Template by Type

**Endpoint**: `GET /api/v1/theme/templates/type`

**Description**: Retrieves a theme template by type and optional resource handle. Useful for determining which template to use for a specific resource.

**Authentication**: Not required (Public)

**Query Parameters**:
- `type` (string, required): Template type (see supported types below)
- `resource_handle` (string, optional): Resource handle for specific templates

**Supported Template Types**:
- `product` - Product page templates
- `collection` - Collection page templates
- `page` - Static page templates
- `article` - Blog article templates
- `blog` - Blog listing templates
- `index` - Home page template
- `cart` - Cart page template
- `search` - Search results template
- `customers/account` - Customer account template
- `customers/order` - Customer order template
- `customers/login` - Customer login template
- `customers/register` - Customer registration template

**Response**:
```json
{
  "success": true,
  "message": "Theme template retrieved successfully",
  "data": {
    "id": "gid://shopify/OnlineStoreTheme/123456789",
    "handle": "product.featured",
    "type": "product",
    "name": "Featured Product Template",
    "suffix": "featured",
    "sections": {
      "main": {
        "type": "product-template",
        "settings": {}
      }
    },
    "settings": {},
    "metadata": null,
    "created_at": "2024-01-15T10:30:00Z",
    "updated_at": "2024-02-20T14:45:00Z"
  },
  "meta": {
    "correlation_id": "abc123-def456-ghi789",
    "timestamp": "2024-02-26T12:00:00Z"
  }
}
```

**Example Requests**:

Get default product template:
```bash
curl -X GET "https://your-domain.com/api/v1/theme/templates/type?type=product" \
  -H "Accept: application/json" \
  -H "X-Currency: USD"
```

Get specific product template:
```bash
curl -X GET "https://your-domain.com/api/v1/theme/templates/type?type=product&resource_handle=featured" \
  -H "Accept: application/json" \
  -H "X-Currency: USD"
```

**Error Responses**:

400 Bad Request (Invalid Type):
```json
{
  "success": false,
  "message": "Invalid template type",
  "errors": {
    "error": "Invalid template type: invalid_type. Supported types: product, collection, page, article, blog, index, cart, search, customers/account, customers/order, customers/login, customers/register"
  },
  "meta": {
    "correlation_id": "abc123-def456-ghi789",
    "timestamp": "2024-02-26T12:00:00Z"
  }
}
```

400 Bad Request (Missing Type):
```json
{
  "success": false,
  "message": "Validation failed",
  "errors": {
    "type": ["The type field is required"]
  },
  "meta": {
    "correlation_id": "abc123-def456-ghi789",
    "timestamp": "2024-02-26T12:00:00Z"
  }
}
```

---

## Data Models

### ThemeTemplateDTO

```php
class ThemeTemplateDTO extends BaseDTO
{
    public readonly string $id;              // Shopify theme template ID
    public readonly string $handle;          // Template handle (e.g., "product.custom")
    public readonly string $type;            // Template type (product, collection, etc.)
    public readonly string $name;            // Human-readable template name
    public readonly ?string $suffix;         // Template suffix (e.g., "custom", "featured")
    public readonly ?array $sections;        // Template sections configuration
    public readonly ?array $settings;        // Template settings
    public readonly ?array $metadata;        // Additional metadata
    public readonly string $createdAt;       // ISO 8601 timestamp
    public readonly string $updatedAt;       // ISO 8601 timestamp
}
```

### Template Handle Format

Template handles follow the pattern: `{type}.{suffix}`

Examples:
- `product` - Default product template
- `product.custom` - Custom product template
- `collection.featured` - Featured collection template
- `page.about` - About page template

---

## Usage Examples

### Mobile App Integration

#### 1. Determine Template for Product

```javascript
// Fetch product details
const product = await fetchProduct('awesome-t-shirt');

// Get appropriate template
const response = await fetch(
  `https://your-domain.com/api/v1/theme/templates/type?type=product&resource_handle=${product.template_suffix}`,
  {
    headers: {
      'Accept': 'application/json',
      'X-Currency': 'USD'
    }
  }
);

const { data: template } = await response.json();

// Render product using template configuration
renderProduct(product, template);
```

#### 2. List All Available Templates

```javascript
async function fetchAllTemplates() {
  let allTemplates = [];
  let cursor = null;
  let hasNext = true;

  while (hasNext) {
    const url = cursor 
      ? `https://your-domain.com/api/v1/theme/templates?limit=20&cursor=${cursor}`
      : `https://your-domain.com/api/v1/theme/templates?limit=20`;

    const response = await fetch(url, {
      headers: {
        'Accept': 'application/json',
        'X-Currency': 'USD'
      }
    });

    const { data, pagination } = await response.json();
    
    allTemplates = [...allTemplates, ...data];
    hasNext = pagination.has_next;
    cursor = pagination.next_cursor;
  }

  return allTemplates;
}
```

#### 3. Get Template by Handle

```javascript
async function getTemplate(handle) {
  const response = await fetch(
    `https://your-domain.com/api/v1/theme/templates/${handle}`,
    {
      headers: {
        'Accept': 'application/json',
        'X-Currency': 'USD'
      }
    }
  );

  if (!response.ok) {
    throw new Error('Template not found');
  }

  const { data } = await response.json();
  return data;
}

// Usage
const template = await getTemplate('product.custom');
```

---

## Performance Considerations

### Caching

1. **Server-Side Cache**: 1-hour TTL with automatic invalidation
2. **Client-Side Cache**: Recommended to cache template data locally
3. **Cache Keys**: Include currency context for multi-currency support

### Best Practices

1. **Fetch Once**: Templates rarely change, fetch once per app session
2. **Preload**: Preload common templates (product, collection, index) on app start
3. **Fallback**: Always have a default template fallback in your app
4. **Error Handling**: Handle 404 errors gracefully with default templates

---

## Error Handling

### Common Error Codes

| Status Code | Description | Solution |
|-------------|-------------|----------|
| 400 | Bad Request - Invalid parameters | Check request parameters |
| 404 | Template Not Found | Use default template or check handle |
| 429 | Rate Limit Exceeded | Implement exponential backoff |
| 500 | Server Error | Retry with exponential backoff |
| 503 | Service Unavailable | Shopify API is down, use cached data |

### Error Response Format

```json
{
  "success": false,
  "message": "Error message",
  "errors": {
    "field": ["Error details"]
  },
  "meta": {
    "correlation_id": "abc123-def456-ghi789",
    "timestamp": "2024-02-26T12:00:00Z"
  }
}
```

---

## Testing

### Unit Tests

```bash
# Run theme service tests
php artisan test --filter=ThemeServiceTest

# Run theme controller tests
php artisan test --filter=ThemeControllerTest

# Run theme DTO tests
php artisan test --filter=ThemeTemplateDTOTest
```

### Manual Testing with Postman

Import the provided Postman collection and test all endpoints:

1. List theme templates
2. Get template by handle
3. Get template by type
4. Test pagination
5. Test error scenarios

---

## GraphQL Queries

### templates_list.graphql

```graphql
query GetThemeTemplates($first: Int = 10, $after: String) {
  shop {
    id
    name
  }
}
```

### template_get.graphql

```graphql
query GetThemeTemplate($handle: String!) {
  shop {
    id
    name
  }
}
```

**Note**: Shopify Storefront API has limited theme template access. These queries may need to be adapted based on your Shopify plan and API access level. Consider using the Admin API for full theme template access.

---

## Security Considerations

1. **Public Access**: All endpoints are public (no authentication required)
2. **Rate Limiting**: Standard rate limiting applies (configured in middleware)
3. **Input Validation**: All inputs are validated and sanitized
4. **CORS**: Configure CORS headers for mobile app domains
5. **Cache Poisoning**: Cache keys include currency context to prevent poisoning

---

## Monitoring & Logging

### Logged Events

1. **Performance Metrics**: All service methods log start/end times
2. **Errors**: All exceptions are logged with correlation IDs
3. **Cache Hits/Misses**: Cache performance is tracked
4. **API Calls**: All Shopify API calls are logged

### Correlation IDs

Every request includes a correlation ID for tracing:
- Header: `X-Correlation-ID`
- Response meta: `correlation_id`

---

## Future Enhancements

1. **Admin API Integration**: Full theme template CRUD operations
2. **Template Validation**: Validate template structure before rendering
3. **Template Preview**: Generate preview images for templates
4. **Template Analytics**: Track template usage and performance
5. **Custom Template Fields**: Support for custom template metadata
6. **Template Versioning**: Track template version history

---

## Support

For issues or questions:
1. Check the correlation ID in the error response
2. Review application logs
3. Verify Shopify API credentials
4. Check Shopify API status
5. Contact development team with correlation ID

---

## Changelog

### Version 1.0.0 (2024-02-26)
- Initial release
- List theme templates endpoint
- Get template by handle endpoint
- Get template by type endpoint
- Intelligent caching with 1-hour TTL
- Full error handling and logging
- Postman collection included
