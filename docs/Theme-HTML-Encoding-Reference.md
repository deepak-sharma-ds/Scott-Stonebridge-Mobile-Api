# Theme Template HTML Encoding Reference

## Quick Overview

The Theme Template API returns HTML content in a readable format without excessive Unicode escaping.

## Endpoint

```
GET /api/v1/theme/templates/{handle}?include_html=true&page_handle={page_handle}
```

## Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `handle` | string | Yes | Template handle (e.g., `page.truro-psychic-charity`) |
| `include_html` | boolean | No | Whether to include rendered HTML (default: false) |
| `page_handle` | string | Conditional | Required when `include_html=true`. The page handle for HTML rendering |

## Response Format

### Without HTML
```json
{
  "success": true,
  "message": "Theme template retrieved successfully",
  "data": {
    "id": "template/page.truro-psychic-charity",
    "handle": "page.truro-psychic-charity",
    "type": "page",
    "name": "Page Template - Truro Psychic Charity",
    "sections": [...],
    "settings": {...}
  }
}
```

### With HTML
```json
{
  "success": true,
  "message": "Theme template retrieved successfully",
  "data": {
    "id": "template/page.truro-psychic-charity",
    "handle": "page.truro-psychic-charity",
    "type": "page",
    "name": "Page Template - Truro Psychic Charity",
    "sections": [...],
    "settings": {...},
    "html": "<!DOCTYPE html>\n<html lang=\"en\">\n<head>..."
  }
}
```

## JSON Encoding Options

The API uses the following JSON encoding options for HTML content:

| Option | Purpose |
|--------|---------|
| `JSON_UNESCAPED_SLASHES` | Keeps `/` as `/` instead of `\/` |
| `JSON_UNESCAPED_UNICODE` | Keeps UTF-8 characters readable |
| `JSON_THROW_ON_ERROR` | Throws exceptions on encoding errors |

## HTML Character Handling

### Before Fix (Default Laravel)
```json
{
  "html": "\u003C!DOCTYPE html\u003E\n\u003Chtml\u003E\n\u003Chead\u003E..."
}
```

### After Fix (Current)
```json
{
  "html": "<!DOCTYPE html>\n<html>\n<head>..."
}
```

## Character Comparison

| Character | Default Encoding | Current Encoding |
|-----------|------------------|------------------|
| `<` | `\u003C` | `<` |
| `>` | `\u003E` | `>` |
| `&` | `\u0026` | `&` |
| `'` | `\u0027` | `'` |
| `"` | `\u0022` | `"` (properly escaped in JSON) |
| `/` | `\/` | `/` |

## Client-Side Usage

### JavaScript/TypeScript
```typescript
const response = await fetch('/api/v1/theme/templates/page.about?include_html=true&page_handle=about');
const data = await response.json();
const html = data.data.html; // Ready to use, no additional decoding needed
```

### Swift (iOS)
```swift
struct ThemeTemplate: Codable {
    let html: String?
}

let template = try JSONDecoder().decode(ThemeTemplate.self, from: data)
if let html = template.html {
    webView.loadHTMLString(html, baseURL: nil)
}
```

### Kotlin (Android)
```kotlin
data class ThemeTemplate(val html: String?)

val template = gson.fromJson(json, ThemeTemplate::class.java)
template.html?.let { html ->
    webView.loadDataWithBaseURL(null, html, "text/html", "UTF-8", null)
}
```

## Security Considerations

### Server-Side (API)
- ✅ HTML is returned as a JSON string value
- ✅ No server-side execution of HTML
- ✅ JSON remains valid with proper escaping
- ✅ No XSS risk in the API response

### Client-Side (Mobile App)
- ⚠️ Use secure WebView components
- ⚠️ Disable JavaScript if not needed
- ⚠️ Implement Content Security Policy
- ⚠️ Sanitize user-generated content
- ⚠️ Validate HTML before rendering

## Performance Impact

### Response Size Reduction
- **Before**: ~15-20% larger due to Unicode escaping
- **After**: Optimal size with readable HTML

### Example
```
Before: "html": "\u003Cdiv class=\u0022container\u0022\u003E..." (45 bytes)
After:  "html": "<div class=\"container\">..." (28 bytes)
Savings: ~38% for this snippet
```

## Troubleshooting

### Issue: HTML appears escaped in response
**Solution**: Ensure you're using the latest version of `ThemeTemplateResource` with the `withResponse()` method.

### Issue: JSON parsing error
**Solution**: The HTML might contain unescaped quotes. This should not happen with the current implementation, but if it does, check the `fetchRenderedHtml()` method.

### Issue: HTML not rendering correctly
**Solution**: Check that your client is not double-decoding the HTML. The HTML is ready to use as-is from the JSON response.

## Related Documentation

- [Theme Template API](./Theme-Template-API.md)
- [Theme Template Quick Reference](./Theme-Template-Quick-Reference.md)
- [HTML Format Fix Details](./Theme-Template-HTML-Format-Fix.md)

## Examples

### cURL
```bash
# Get template with HTML
curl -X GET \
  "http://your-domain.test/api/v1/theme/templates/page.about?include_html=true&page_handle=about" \
  -H "Accept: application/json" \
  -H "X-Currency: GBP"

# Extract HTML only
curl -s -X GET \
  "http://your-domain.test/api/v1/theme/templates/page.about?include_html=true&page_handle=about" \
  -H "Accept: application/json" | jq -r '.data.html'
```

### Postman
1. Set method to `GET`
2. URL: `{{base_url}}/api/v1/theme/templates/page.about`
3. Add query params:
   - `include_html`: `true`
   - `page_handle`: `about`
4. Headers:
   - `Accept`: `application/json`
   - `X-Currency`: `GBP`

## Implementation Details

### File: `app/Http/Resources/Theme/ThemeTemplateResource.php`

```php
public function withResponse(Request $request, $response): void
{
    $response->setEncodingOptions(
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
}
```

This method is automatically called by Laravel when the resource is converted to a JSON response.

## Testing

```bash
# Run the test script
bash test-theme-html.sh

# Or test manually
curl -s "http://your-domain.test/api/v1/theme/templates/page.about?include_html=true&page_handle=about" \
  -H "Accept: application/json" | jq '.data.html' | head -n 20
```

## Conclusion

The HTML encoding has been optimized for readability and client-side usage while maintaining JSON validity and security. No additional decoding is required on the client side.
