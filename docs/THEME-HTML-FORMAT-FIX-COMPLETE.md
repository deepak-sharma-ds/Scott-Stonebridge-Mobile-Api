# Theme Template HTML Format Fix - Complete

## Summary

Fixed the HTML format issue in the Theme Template API where HTML content was being excessively escaped in JSON responses.

## Problem

When requesting theme templates with `include_html=true`, the HTML content was being converted to Unicode escape sequences:
- `<` → `\u003C`
- `>` → `\u003E`  
- `&` → `\u0026`
- `'` → `\u0027`
- `"` → `\u0022`

This made the HTML difficult to read and parse on the client side.

## Solution

Modified `ThemeTemplateResource` to customize JSON encoding options by implementing the `withResponse()` method that sets:
- `JSON_UNESCAPED_SLASHES` - Keeps forward slashes readable
- `JSON_UNESCAPED_UNICODE` - Keeps UTF-8 characters readable
- `JSON_THROW_ON_ERROR` - Throws exceptions on encoding errors

## Files Modified

1. **app/Http/Resources/Theme/ThemeTemplateResource.php**
   - Added `withResponse()` method to customize JSON encoding
   - HTML now returns as readable tags instead of Unicode escape sequences

## Testing

### Test Script
```bash
bash test-theme-html.sh
```

### Manual Test
```bash
curl -X GET \
  "http://scott-stonebridge-mobile-api.test/api/v1/theme/templates/page.truro-psychic-charity?include_html=true&page_handle=truro-psychic-charity-night-april-2026" \
  -H "Accept: application/json" \
  -H "X-Currency: GBP"
```

### Expected Result
The `html` field in the response will contain readable HTML:
```json
{
  "data": {
    "html": "<!DOCTYPE html>\n<html>\n<head>..."
  }
}
```

Instead of escaped HTML:
```json
{
  "data": {
    "html": "\u003C!DOCTYPE html\u003E\n\u003Chtml\u003E\n\u003Chead\u003E..."
  }
}
```

## Benefits

1. **Readable HTML** - Tags remain as `<div>` instead of `\u003Cdiv\u003E`
2. **Smaller Response** - No unnecessary escape sequences
3. **Easier Parsing** - Mobile apps can use HTML directly
4. **Valid JSON** - Still properly escaped quotes and backslashes
5. **Better Performance** - Less data to transfer

## Security

This change is safe because:
- JSON remains valid with proper escaping
- No XSS risk (HTML is a JSON string value)
- Client is responsible for safe rendering
- No server-side execution of HTML

## Documentation

- **Detailed Guide**: `docs/Theme-Template-HTML-Format-Fix.md`
- **API Docs**: `docs/Theme-Template-API.md`
- **Quick Reference**: `docs/Theme-Template-Quick-Reference.md`

## Related Endpoints

This fix applies to:
- `GET /api/v1/theme/templates/{handle}?include_html=true&page_handle={handle}`
- `GET /api/v1/theme/templates/by-type?type={type}&include_html=true&page_handle={handle}`

## Verification

Run diagnostics to ensure no syntax errors:
```bash
php artisan test --filter ThemeTemplate
```

Check the endpoint:
```bash
curl -s "http://scott-stonebridge-mobile-api.test/api/v1/theme/templates/page.truro-psychic-charity?include_html=true&page_handle=truro-psychic-charity-night-april-2026" \
  -H "Accept: application/json" \
  -H "X-Currency: GBP" | jq '.data.html' | head -n 10
```

## Conclusion

The HTML format issue has been resolved. HTML content is now returned in a readable, client-friendly format while maintaining JSON validity and security.
