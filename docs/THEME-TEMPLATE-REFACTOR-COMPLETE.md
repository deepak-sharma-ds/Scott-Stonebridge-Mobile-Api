# Theme Template API Refactor - Complete

## Summary

The Theme Template API has been successfully refactored to use Shopify Admin API for fetching theme template assets from Online Store 2.0.

## What Changed

### Before (Incorrect)
- Attempted to fetch template data from Storefront API
- Returned mock/empty data
- Could not access actual theme templates

### After (Correct)
- Fetches theme template assets from Admin REST API
- Returns actual template JSON structure
- Properly parses sections, blocks, and settings

## Understanding the Response

### What the Template API Returns
The Template API returns the **structure** of your page:

```json
{
  "sections": [
    {
      "id": "custom_section_Q8JgFJ",
      "type": "custom-section",
      "settings": {
        "background_color": "#52199f",
        "text_color": "#ffffff"
      },
      "blocks": [...]
    }
  ],
  "settings": {},
  "order": ["custom_section_Q8JgFJ", "main"]
}
```

This is **correct behavior** - Shopify theme templates are JSON configuration files that define:
- Which sections to use
- Section settings and styling
- Block structure
- Layout order

### What the Template API Does NOT Return
- HTML content
- Rendered text
- Images or media
- Actual page body content

## Getting Page Content

To get the actual HTML content, use the **Content API**:

### Endpoint
```bash
GET /api/v1/pages/{handle}
```

### Example
```bash
curl --location 'http://scott-stonebridge-mobile-api.test/api/v1/pages/truro-psychic-charity' \
--header 'Accept: application/json' \
--header 'X-Currency: GBP'
```

### Response
```json
{
  "success": true,
  "message": "Page retrieved successfully",
  "data": {
    "id": "gid://shopify/Page/123",
    "title": "Truro Psychic Charity",
    "handle": "truro-psychic-charity",
    "body": "<div>...HTML content here...</div>",
    "body_summary": "...",
    "seo": {
      "title": "...",
      "description": "..."
    }
  }
}
```

## API Usage Guide

### For Simple Content Display (Recommended)
Use the Content API only:

```bash
GET /api/v1/pages/truro-psychic-charity
```

Render the `body` field in a WebView or HTML renderer.

### For Custom Native Rendering
Use both APIs:

1. **Get content:**
   ```bash
   GET /api/v1/pages/truro-psychic-charity
   ```

2. **Get template structure:**
   ```bash
   GET /api/v1/theme/templates/page.truro-psychic-charity
   ```

3. **Combine in your app:**
   - Use template structure to determine layout
   - Use content for actual text/HTML
   - Render sections natively based on template config

## Available Endpoints

### Template API (Structure)
```bash
# Get template by handle
GET /api/v1/theme/templates/{handle}

# Examples
GET /api/v1/theme/templates/page
GET /api/v1/theme/templates/page.about
GET /api/v1/theme/templates/product.custom

# Get template by type
GET /api/v1/theme/templates/by-type?type=page&suffix=about
```

### Content API (HTML Content)
```bash
# Get page content
GET /api/v1/pages/{handle}

# Examples
GET /api/v1/pages/truro-psychic-charity
GET /api/v1/pages/about
GET /api/v1/pages/contact
```

## Configuration

### Environment Variables
Add to `.env`:

```env
# Optional: specify theme ID, otherwise fetches active theme
SHOPIFY_THEME_ID=
```

### Required Permissions
Shopify Admin API access token needs:
- `read_themes` - To fetch theme assets

## Files Changed

### New Files
- `app/Services/Shopify/ThemeTemplateService.php` - New service using Admin API
- `docs/Theme-Template-API-Refactor.md` - Technical documentation
- `docs/Theme-Template-Content-Strategy.md` - Usage guide

### Modified Files
- `app/Contracts/Services/ThemeServiceInterface.php` - Updated interface
- `app/DTOs/Theme/ThemeTemplateDTO.php` - Added `order` field
- `app/Http/Controllers/Api/V1/ThemeController.php` - Removed list endpoint
- `app/Http/Resources/Theme/ThemeTemplateResource.php` - Added `order` field
- `app/Providers/AppServiceProvider.php` - Updated service binding
- `config/shopify.php` - Added `theme_id` config
- `.env.example` - Added `SHOPIFY_THEME_ID`
- `routes/api_v1.php` - Updated routes
- `postman/Theme-Template-API.postman_collection.json` - Updated collection

### Deprecated Files
- `app/Services/Shopify/ThemeService.php` - Old implementation (keep for reference)

## Testing

### Test Template API
```bash
curl --location 'http://scott-stonebridge-mobile-api.test/api/v1/theme/templates/page.truro-psychic-charity' \
--header 'Accept: application/json' \
--header 'X-Currency: GBP'
```

Expected: Template structure with sections, blocks, settings

### Test Content API
```bash
curl --location 'http://scott-stonebridge-mobile-api.test/api/v1/pages/truro-psychic-charity' \
--header 'Accept: application/json' \
--header 'X-Currency: GBP'
```

Expected: Page content with HTML body

## Mobile App Integration

### React Native Example
```javascript
// Fetch page content
const response = await fetch(
  `${API_URL}/api/v1/pages/truro-psychic-charity`,
  {
    headers: {
      'Accept': 'application/json',
      'X-Currency': 'GBP'
    }
  }
);

const { data } = await response.json();

// Render in WebView
<WebView 
  source={{ html: data.body }}
  style={{ flex: 1 }}
/>
```

## Key Takeaways

1. **Template API = Structure** - Returns JSON configuration of sections/blocks
2. **Content API = Content** - Returns HTML body and page data
3. **For most apps** - Use Content API only
4. **For custom rendering** - Use both APIs together
5. **The refactor is complete** - Template API now correctly fetches from Admin API

## Next Steps

1. Update mobile app to use Content API for page content
2. Optionally use Template API for custom section rendering
3. Test with your actual Shopify pages
4. Update any documentation referencing the old Template API

## Support

For questions or issues:
- See `docs/Theme-Template-API-Refactor.md` for technical details
- See `docs/Theme-Template-Content-Strategy.md` for usage patterns
- Check Postman collection for example requests
