# Theme Template HTML Format Fix

## Issue Description

When requesting theme templates with `include_html=true`, the HTML content was being excessively escaped in the JSON response due to Laravel's default JSON encoding options.

### Example Request
```bash
curl --location 'http://scott-stonebridge-mobile-api.test/api/v1/theme/templates/page.truro-psychic-charity?include_html=true&page_handle=truro-psychic-charity-night-april-2026' \
  --header 'Accept: application/json' \
  --header 'X-Currency: GBP'
```

### Problem
Laravel's default JSON encoding uses flags like `JSON_HEX_TAG`, `JSON_HEX_APOS`, `JSON_HEX_AMP`, and `JSON_HEX_QUOT` which convert HTML characters to Unicode escape sequences:
- `<` becomes `\u003C`
- `>` becomes `\u003E`
- `&` becomes `\u0026`
- `'` becomes `\u0027`
- `"` becomes `\u0022`

This makes the HTML difficult to read and parse on the client side.

## Solution

Modified `ThemeTemplateResource` to customize the JSON encoding options by implementing the `withResponse()` method.

### Changes Made

**File:** `app/Http/Resources/Theme/ThemeTemplateResource.php`

Added the `withResponse()` method to set custom JSON encoding options:

```php
/**
 * Customize the response for the resource.
 * 
 * Removes HTML escaping flags to allow HTML content to be properly
 * encoded in the JSON response without excessive escaping.
 * 
 * Note: The HTML will still be valid JSON (quotes and backslashes escaped),
 * but HTML tags won't be converted to unicode escape sequences.
 * 
 * @param Request $request
 * @param \Illuminate\Http\JsonResponse $response
 * @return void
 */
public function withResponse(Request $request, $response): void
{
    // Use standard JSON encoding without HTML entity escaping
    // This keeps HTML readable while maintaining valid JSON
    $response->setEncodingOptions(
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
}
```

### JSON Encoding Options Explained

- **JSON_UNESCAPED_SLASHES**: Prevents forward slashes `/` from being escaped as `\/`
- **JSON_UNESCAPED_UNICODE**: Prevents Unicode characters from being escaped (keeps UTF-8 readable)
- **JSON_THROW_ON_ERROR**: Throws an exception on encoding errors instead of returning false

### Benefits

1. **Readable HTML**: HTML tags remain as `<div>` instead of `\u003Cdiv\u003E`
2. **Smaller Response Size**: No unnecessary escape sequences
3. **Easier Client Parsing**: Mobile apps can directly use the HTML without additional decoding
4. **Valid JSON**: The response is still valid JSON with proper escaping of quotes and backslashes

## Testing

### Test Script
A test script has been created at `test-theme-html.sh` to verify the fix:

```bash
bash test-theme-html.sh
```

### Manual Testing

1. **Without HTML:**
```bash
curl -X GET \
  "http://scott-stonebridge-mobile-api.test/api/v1/theme/templates/page.truro-psychic-charity" \
  -H "Accept: application/json" \
  -H "X-Currency: GBP"
```

2. **With HTML:**
```bash
curl -X GET \
  "http://scott-stonebridge-mobile-api.test/api/v1/theme/templates/page.truro-psychic-charity?include_html=true&page_handle=truro-psychic-charity-night-april-2026" \
  -H "Accept: application/json" \
  -H "X-Currency: GBP"
```

### Expected Response Format

```json
{
  "success": true,
  "message": "Theme template retrieved successfully",
  "data": {
    "id": "template/page.truro-psychic-charity",
    "handle": "page.truro-psychic-charity",
    "type": "page",
    "name": "Page Template - Truro Psychic Charity",
    "suffix": "truro-psychic-charity",
    "sections": [...],
    "settings": {...},
    "order": [...],
    "metadata": {...},
    "html": "<!DOCTYPE html>\n<html>...",
    "created_at": "2026-03-09T...",
    "updated_at": "2026-03-09T..."
  }
}
```

Note: The `html` field will contain readable HTML with proper tags like `<html>`, `<body>`, `<div>`, etc., instead of Unicode escape sequences.

## Security Considerations

### Is This Safe?

Yes, this approach is safe because:

1. **JSON Validity**: The response is still valid JSON. Quotes and backslashes are properly escaped.
2. **No XSS Risk**: The HTML is returned as a JSON string value, not executed in the API response.
3. **Client Responsibility**: The mobile app is responsible for safely rendering the HTML (e.g., using WebView with proper security settings).

### Client-Side Rendering

When rendering the HTML on the client side (mobile app), ensure:

1. Use a secure WebView component
2. Disable JavaScript execution if not needed
3. Sanitize any user-generated content within the HTML
4. Use Content Security Policy (CSP) headers if applicable

## Related Files

- `app/Http/Resources/Theme/ThemeTemplateResource.php` - Resource with custom JSON encoding
- `app/Services/Shopify/ThemeTemplateService.php` - Service that fetches HTML from Shopify
- `app/DTOs/Theme/ThemeTemplateDTO.php` - DTO that holds the HTML data
- `app/Http/Controllers/Api/V1/ThemeController.php` - Controller handling the endpoint

## API Documentation

The endpoint is documented in:
- `docs/Theme-Template-API.md`
- `docs/Theme-Template-Quick-Reference.md`
- Postman Collection: `postman/Theme-Template-API.postman_collection.json`

## Conclusion

The HTML format issue has been resolved by customizing the JSON encoding options in the `ThemeTemplateResource`. The HTML content is now returned in a readable format while maintaining valid JSON structure and security.
