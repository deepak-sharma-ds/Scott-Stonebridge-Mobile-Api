# Theme Template API - Quick Reference

## Endpoints

### 1. Get Active Theme
```
GET /api/v1/theme/active
```
Returns the active theme ID and name.

**Response**:
```json
{
  "data": {
    "theme_id": 123456789,
    "theme_name": "Dawn"
  }
}
```

---

### 2. Get Template by Handle
```
GET /api/v1/theme/templates/{handle}
```

**Query Parameters**:
- `include_html` (boolean, optional) - Include rendered HTML
- `page_handle` (string, required if include_html=true) - Page handle

**Examples**:
```bash
# JSON only
GET /api/v1/theme/templates/page.about

# JSON + HTML
GET /api/v1/theme/templates/page.about?include_html=true&page_handle=about
```

---

### 3. Get Template by Type
```
GET /api/v1/theme/templates/by-type
```

**Query Parameters**:
- `type` (string, required) - Template type
- `suffix` (string, optional) - Template suffix
- `include_html` (boolean, optional) - Include rendered HTML
- `page_handle` (string, required if include_html=true) - Page handle

**Valid Types**: `product`, `collection`, `page`, `article`, `blog`, `index`, `cart`, `search`

**Examples**:
```bash
# Default page template
GET /api/v1/theme/templates/by-type?type=page

# Custom page template
GET /api/v1/theme/templates/by-type?type=page&suffix=about

# With HTML
GET /api/v1/theme/templates/by-type?type=page&suffix=about&include_html=true&page_handle=about
```

---

### 4. Get Template JSON
```
GET /api/v1/theme/templates/json
```

**Query Parameters**:
- `template_name` (string, required) - Template name
- `theme_id` (integer, optional) - Theme ID

**Example**:
```bash
GET /api/v1/theme/templates/json?template_name=truro-psychic-charity
```

**Response**:
```json
{
  "data": {
    "template_name": "truro-psychic-charity",
    "sections": {...},
    "blocks": [...],
    "order": [...],
    "settings": {...}
  }
}
```

---

### 5. Get Rendered HTML
```
GET /api/v1/theme/templates/html
```

**Query Parameters**:
- `handle` (string, required) - Page handle

**Example**:
```bash
GET /api/v1/theme/templates/html?handle=about
```

**Response**:
```json
{
  "data": {
    "html": "<html>...</html>"
  }
}
```

---

## Service Methods

```php
use App\Services\Shopify\ThemeTemplateService;

$service = app(ThemeTemplateService::class);

// Get active theme
$theme = $service->getActiveTheme();

// Get template by handle
$template = $service->getTemplateByHandle('page.about');

// Get template with HTML
$template = $service->getTemplateByHandle('page.about', true, 'about');

// Get template by type
$template = $service->getTemplateByType('page', 'about');

// Get template JSON
$json = $service->getTemplateJson('truro-psychic-charity');

// Get rendered HTML
$html = $service->fetchRenderedHtml('about');
```

---

## Response Structure

### Template Response
```json
{
  "id": "template/page.about",
  "handle": "page.about",
  "type": "page",
  "name": "Page Template - About",
  "suffix": "about",
  "sections": [...],
  "settings": {...},
  "order": [...],
  "metadata": {...},
  "html": "<html>...</html>",  // Optional
  "created_at": "2024-01-01T00:00:00Z",
  "updated_at": "2024-01-01T00:00:00Z"
}
```

---

## Caching

| Resource | Duration | Key |
|----------|----------|-----|
| Active Theme | 30 min | `shopify:active_theme` |
| Template JSON | 10 min | `shopify:theme_template:...` |
| Rendered HTML | None | N/A |

---

## Error Codes

| Code | Message | Cause |
|------|---------|-------|
| 404 | Theme template not found | Invalid template handle |
| 404 | Page not found | Invalid page handle |
| 400 | Invalid template type | Unsupported template type |
| 500 | Failed to fetch theme template | API error |

---

## Configuration

```env
SHOPIFY_STORE_DOMAIN=your-store.myshopify.com
SHOPIFY_ACCESS_TOKEN=your-admin-api-token
SHOPIFY_API_VERSION=2024-07
SHOPIFY_THEME_ID=123456789  # Optional
```

---

## Common Use Cases

### 1. Display Page Content in Mobile App
```bash
GET /api/v1/theme/templates/page.about
```
Parse `sections` and `blocks` to render native UI.

### 2. Show Web View of Page
```bash
GET /api/v1/theme/templates/html?handle=about
```
Display HTML in WebView component.

### 3. Get Both JSON and HTML
```bash
GET /api/v1/theme/templates/page.about?include_html=true&page_handle=about
```
Use JSON for native UI, fallback to HTML for complex content.

### 4. Check Active Theme
```bash
GET /api/v1/theme/active
```
Verify which theme is currently active.

### 5. Get Raw Template Data
```bash
GET /api/v1/theme/templates/json?template_name=truro-psychic-charity
```
Access raw template configuration.

---

## Testing

```bash
# Test all endpoints
curl http://localhost/api/v1/theme/active
curl http://localhost/api/v1/theme/templates/page.about
curl "http://localhost/api/v1/theme/templates/page.about?include_html=true&page_handle=about"
curl "http://localhost/api/v1/theme/templates/by-type?type=page&suffix=about"
curl "http://localhost/api/v1/theme/templates/json?template_name=truro-psychic-charity"
curl "http://localhost/api/v1/theme/templates/html?handle=about"
```

---

## Performance Tips

1. **Cache aggressively** - Templates change infrequently
2. **Request HTML only when needed** - It's slower to fetch
3. **Use template JSON for native UI** - Better performance
4. **Fallback to HTML for complex content** - Rich text, custom sections
5. **Monitor API rate limits** - Implement exponential backoff

---

## Support

For detailed documentation, see:
- `docs/Theme-Template-Service-Refactor.md` - Complete documentation
- `THEME-TEMPLATE-SERVICE-REFACTOR-COMPLETE.md` - Implementation summary
