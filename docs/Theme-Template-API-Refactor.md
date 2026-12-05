# Theme Template API Refactor

## Overview

This document describes the refactored Theme Template API implementation that correctly retrieves template data from Shopify Online Store 2.0 using the Admin API.

## Problem Statement

The previous implementation attempted to fetch template-related data through the Storefront API, which does not expose theme template or section configuration. This resulted in incomplete or empty data being returned.

### Why the Previous Approach Failed

In Shopify Online Store 2.0:
- Page content is rendered via theme JSON templates
- Section content is defined inside theme assets
- **Storefront API cannot access theme template or section configuration**

## Solution

The refactored implementation uses the **Shopify Admin REST API** to fetch theme template assets directly from the theme files.

### Correct Template Data Flow

1. **Determine Template Name**
   - Template names are derived from page metadata
   - Format: `templates/{type}.{suffix}.json` or `templates/{type}.json`
   - Examples:
     - `templates/page.about.json` (page with "about" suffix)
     - `templates/page.json` (default page template)
     - `templates/product.custom.json` (product with "custom" suffix)

2. **Fetch Theme Template Asset**
   - Use Shopify Admin REST API
   - Endpoint: `GET /admin/api/{version}/themes/{theme_id}/assets.json`
   - Query parameter: `asset[key]=templates/{template_file}`
   - Response contains `asset.value` with the template JSON structure

3. **Parse Template JSON**
   - Extract sections, blocks, settings, and order
   - Normalize the data structure
   - Return structured template data

## Architecture

### New Service: `ThemeTemplateService`

Located at: `app/Services/Shopify/ThemeTemplateService.php`

**Responsibilities:**
- Resolve template names from handles
- Fetch template assets from Shopify Admin API
- Parse template JSON structure
- Return normalized template data
- Handle caching with 1-hour TTL

**Key Methods:**
- `getTemplateByHandle(string $handle): ThemeTemplateDTO`
- `getTemplateByType(string $type, ?string $suffix = null): ThemeTemplateDTO`

### Updated DTO: `ThemeTemplateDTO`

Located at: `app/DTOs/Theme/ThemeTemplateDTO.php`

**Properties:**
- `id`: Template identifier
- `handle`: Template handle (e.g., "page.about")
- `type`: Template type (page, product, collection, etc.)
- `name`: Human-readable template name
- `suffix`: Optional template suffix
- `sections`: Array of section configurations
- `settings`: Template-level settings
- `order`: Section order array
- `metadata`: Additional metadata (wrapper, layout)
- `createdAt`: Creation timestamp
- `updatedAt`: Update timestamp

### Section Structure

Each section in the `sections` array contains:
```php
[
    'id' => 'section-id',
    'type' => 'section-type',
    'settings' => [...],
    'blocks' => [
        [
            'id' => 'block-id',
            'type' => 'block-type',
            'settings' => [...]
        ]
    ]
]
```

## API Endpoints

### Get Template by Handle

**Endpoint:** `GET /api/v1/theme/templates/{handle}`

**Parameters:**
- `handle` (path): Template handle (e.g., "page", "page.about", "product.custom")

**Example Request:**
```bash
GET /api/v1/theme/templates/page.about
```

**Example Response:**
```json
{
    "success": true,
    "message": "Theme template retrieved successfully",
    "data": {
        "id": "template/page.about",
        "handle": "page.about",
        "type": "page",
        "name": "Page Template - About",
        "suffix": "about",
        "sections": [
            {
                "id": "main",
                "type": "main-page",
                "settings": {
                    "show_title": true
                },
                "blocks": []
            },
            {
                "id": "rich_text",
                "type": "rich-text",
                "settings": {
                    "heading": "Welcome"
                },
                "blocks": [
                    {
                        "id": "text-1",
                        "type": "text",
                        "settings": {
                            "content": "Hello world"
                        }
                    }
                ]
            }
        ],
        "settings": {},
        "order": ["main", "rich_text"],
        "metadata": {
            "wrapper": null,
            "layout": "theme"
        },
        "created_at": "2024-01-01T00:00:00Z",
        "updated_at": "2024-01-01T00:00:00Z"
    }
}
```

### Get Template by Type

**Endpoint:** `GET /api/v1/theme/templates/by-type`

**Query Parameters:**
- `type` (required): Template type (page, product, collection, article, etc.)
- `suffix` (optional): Template suffix for alternate templates

**Example Request:**
```bash
GET /api/v1/theme/templates/by-type?type=page&suffix=about
```

**Example Response:**
Same structure as "Get Template by Handle"

## Configuration

### Environment Variables

Add to `.env`:
```env
# Optional: specify theme ID, otherwise fetches active theme
SHOPIFY_THEME_ID=
```

### Required Shopify Permissions

The Shopify Admin API access token must have the following scopes:
- `read_themes` - Required to fetch theme assets

## Error Handling

### Template Not Found (404)
```json
{
    "success": false,
    "message": "Theme template not found",
    "data": null
}
```

### Invalid Template Type (400)
```json
{
    "success": false,
    "message": "Invalid template type",
    "data": {
        "error": "Invalid template type: invalid. Supported types: product, collection, page, article, blog, index, cart, search, customers/account, customers/order, customers/login, customers/register"
    }
}
```

### API Error (500)
```json
{
    "success": false,
    "message": "Failed to fetch theme template",
    "data": {
        "error": "Error message details"
    }
}
```

## Caching

- **Cache TTL:** 1 hour (3600 seconds)
- **Cache Tags:** `theme_template`, `{handle}`
- **Cache Strategy:** Uses `ShopifyCacheStrategy` for consistent key generation
- **Fallback:** If cache fails, fetches directly from Shopify API

## Supported Template Types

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

## Migration Notes

### Breaking Changes

1. **Removed Endpoint:** `GET /api/v1/theme/templates` (list templates)
   - This endpoint was removed because it returned mock data
   - Use specific template endpoints instead

2. **Parameter Change:** `resource_handle` → `suffix`
   - Old: `GET /api/v1/theme/templates/by-type?type=page&resource_handle=about`
   - New: `GET /api/v1/theme/templates/by-type?type=page&suffix=about`

3. **Response Structure:** Added `order` field
   - The response now includes a `order` array that specifies section rendering order

### What Remains Unchanged

- **Page Storefront API:** No changes to page fetching service
- **Storefront API Integration:** Continues to work as before
- **Page GraphQL Queries:** No modifications to existing queries

## Usage Examples

### Fetch Default Page Template

```php
use App\Contracts\Services\ThemeServiceInterface;

$themeService = app(ThemeServiceInterface::class);
$template = $themeService->getTemplateByHandle('page');
```

### Fetch Custom Page Template

```php
$template = $themeService->getTemplateByHandle('page.about');
```

### Fetch Template by Type

```php
$template = $themeService->getTemplateByType('page', 'about');
```

### Access Template Sections

```php
$template = $themeService->getTemplateByHandle('page.about');

foreach ($template->sections as $section) {
    echo "Section ID: {$section['id']}\n";
    echo "Section Type: {$section['type']}\n";
    
    foreach ($section['blocks'] as $block) {
        echo "  Block ID: {$block['id']}\n";
        echo "  Block Type: {$block['type']}\n";
    }
}
```

## Testing

### Manual Testing

1. **Test with default template:**
   ```bash
   curl http://localhost:8000/api/v1/theme/templates/page
   ```

2. **Test with custom template:**
   ```bash
   curl http://localhost:8000/api/v1/theme/templates/page.about
   ```

3. **Test by type:**
   ```bash
   curl "http://localhost:8000/api/v1/theme/templates/by-type?type=page&suffix=about"
   ```

### Expected Behavior

- Returns structured template data with sections and blocks
- Caches responses for 1 hour
- Returns 404 for non-existent templates
- Returns 400 for invalid template types

## Performance Considerations

1. **Caching:** All template requests are cached for 1 hour
2. **Theme ID Caching:** Active theme ID is fetched once and can be configured
3. **HTTP Timeouts:** Configurable via `SHOPIFY_HTTP_TIMEOUT` (default: 30s)
4. **Circuit Breaker:** Protects against cascading failures

## Security Considerations

1. **Public Endpoints:** Template endpoints are public (no authentication required)
2. **Rate Limiting:** Subject to standard API rate limits
3. **Access Token:** Admin API access token must be kept secure
4. **Input Validation:** Template handles and types are validated

## Future Enhancements

1. **Template Listing:** Add endpoint to list available templates from theme
2. **Template Validation:** Validate template JSON structure
3. **Template Caching:** Add cache warming for frequently accessed templates
4. **Template Versioning:** Track template changes over time

## References

- [Shopify Admin REST API - Themes](https://shopify.dev/docs/api/admin-rest/2024-07/resources/theme)
- [Shopify Admin REST API - Assets](https://shopify.dev/docs/api/admin-rest/2024-07/resources/asset)
- [Shopify Online Store 2.0](https://shopify.dev/docs/themes/architecture)
- [Theme JSON Templates](https://shopify.dev/docs/themes/architecture/templates/json-templates)
