# Theme Template API - Quick Reference

## Endpoints

### List Templates
```bash
GET /api/v1/theme/templates?limit=10&cursor=abc123
```

### Get by Handle
```bash
GET /api/v1/theme/templates/product.custom
```

### Get by Type
```bash
GET /api/v1/theme/templates/type?type=product&resource_handle=featured
```

## Template Types

| Type | Description | Example Handle |
|------|-------------|----------------|
| `product` | Product pages | `product.custom` |
| `collection` | Collection pages | `collection.featured` |
| `page` | Static pages | `page.about` |
| `article` | Blog articles | `article.default` |
| `blog` | Blog listings | `blog.news` |
| `index` | Home page | `index` |
| `cart` | Cart page | `cart` |
| `search` | Search results | `search` |
| `customers/account` | Account page | `customers/account` |
| `customers/order` | Order details | `customers/order` |
| `customers/login` | Login page | `customers/login` |
| `customers/register` | Registration | `customers/register` |

## Response Structure

```json
{
  "success": true,
  "message": "Theme template retrieved successfully",
  "data": {
    "id": "gid://shopify/OnlineStoreTheme/123",
    "handle": "product.custom",
    "type": "product",
    "name": "Custom Product Template",
    "suffix": "custom",
    "sections": {},
    "settings": {},
    "metadata": null,
    "created_at": "2024-01-15T10:30:00Z",
    "updated_at": "2024-02-20T14:45:00Z"
  },
  "meta": {
    "correlation_id": "abc123-def456",
    "timestamp": "2024-02-26T12:00:00Z"
  }
}
```

## Error Codes

| Code | Description | Solution |
|------|-------------|----------|
| 400 | Bad Request | Check parameters |
| 404 | Not Found | Verify handle/type |
| 429 | Rate Limited | Retry with backoff |
| 500 | Server Error | Check logs |

## Headers

```
Accept: application/json
X-Currency: USD
X-Correlation-ID: (auto-generated)
```

## Caching

- **TTL**: 1 hour
- **Strategy**: Server-side with fallback
- **Recommendation**: Cache client-side

## Mobile App Usage

```javascript
// Fetch template
const template = await fetch(
  `${API_URL}/theme/templates/type?type=product`,
  { headers: { 'X-Currency': 'USD' } }
).then(r => r.json());

// Use template
renderProduct(product, template.data);
```

## Testing

```bash
# Run tests
php artisan test --filter=ThemeTemplate

# Check diagnostics
php artisan test tests/Examples/ThemeTemplateApiExampleTest.php
```

## Files

- Controller: `app/Http/Controllers/Api/V1/ThemeController.php`
- Service: `app/Services/Shopify/ThemeService.php`
- DTO: `app/DTOs/Theme/ThemeTemplateDTO.php`
- Resource: `app/Http/Resources/Theme/ThemeTemplateResource.php`
- Routes: `routes/api_v1.php`
- Docs: `docs/Theme-Template-API.md`

## Common Patterns

### Get Product Template
```bash
curl "https://api.example.com/api/v1/theme/templates/type?type=product&resource_handle=featured"
```

### Get Collection Template
```bash
curl "https://api.example.com/api/v1/theme/templates/type?type=collection"
```

### Get Home Template
```bash
curl "https://api.example.com/api/v1/theme/templates/type?type=index"
```

### Pagination
```bash
# Page 1
curl "https://api.example.com/api/v1/theme/templates?limit=10"

# Page 2 (use cursor from previous response)
curl "https://api.example.com/api/v1/theme/templates?limit=10&cursor=abc123"
```

## Performance Tips

1. Cache templates locally in mobile app
2. Preload common templates on app start
3. Use pagination for large lists
4. Implement exponential backoff for retries
5. Monitor cache hit rates

## Security

- All endpoints are public
- Rate limiting: Standard limits apply
- CORS: Configure for mobile domains
- Input validation: Automatic
- Error sanitization: Production-safe

## Monitoring

Track these metrics:
- Response times
- Cache hit/miss ratio
- Error rates
- Template usage patterns

## Support

1. Check correlation ID in response
2. Review logs with correlation ID
3. Verify Shopify API status
4. Check configuration
5. Contact dev team with correlation ID
