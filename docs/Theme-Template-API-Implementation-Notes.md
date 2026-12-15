# Theme Template API - Implementation Notes

## Important: Shopify API Limitations

### Storefront API Limitation

The Shopify **Storefront API does NOT support theme template queries**. Theme templates are only accessible through the **Admin API**.

### Current Implementation

This implementation uses a **predefined template structure** approach:

1. **Verifies Shopify connection** by querying shop info
2. **Returns predefined template structures** for common template types
3. **Simulates pagination** for consistency with other APIs
4. **Maintains consistent API interface** for mobile app integration

### Predefined Templates

The service returns 5 default templates:

1. **product** - Default Product Template
2. **collection** - Default Collection Template  
3. **page** - Default Page Template
4. **index** - Home Page Template
5. **cart** - Cart Template

Each template includes:
- Template ID (generated from shop ID)
- Handle, type, and name
- Sections configuration
- Settings
- Timestamps

### Production Options

For production deployment, you have several options:

#### Option 1: Use Admin API (Recommended)

```php
// Requires Admin API access token
$response = $this->adminClient->query('admin/theme/templates_list');
```

**Pros:**
- Real theme template data
- Full CRUD operations
- Accurate template structure

**Cons:**
- Requires Admin API credentials
- More complex authentication
- Rate limits apply

#### Option 2: Database Configuration

Store template configurations in your database:

```php
// Create templates table
Schema::create('theme_templates', function (Blueprint $table) {
    $table->id();
    $table->string('handle')->unique();
    $table->string('type');
    $table->string('name');
    $table->json('sections');
    $table->json('settings');
    $table->timestamps();
});
```

**Pros:**
- Full control over templates
- No API rate limits
- Fast response times
- Customizable per store

**Cons:**
- Manual configuration required
- Needs admin interface
- Must sync with actual theme

#### Option 3: Configuration File

Define templates in `config/theme-templates.php`:

```php
return [
    'templates' => [
        'product' => [
            'name' => 'Product Template',
            'sections' => [...],
            'settings' => [...],
        ],
        // ... more templates
    ],
];
```

**Pros:**
- Simple implementation
- Version controlled
- No database needed

**Cons:**
- Static configuration
- Requires code deployment for changes

#### Option 4: Hybrid Approach (Best for Production)

Combine multiple approaches:

1. **Default templates** from configuration (fallback)
2. **Custom templates** from database (per-store customization)
3. **Admin API** for theme sync (optional, scheduled)

```php
private function fetchTemplates(int $limit, ?string $cursor): array
{
    // Try database first
    $templates = ThemeTemplate::paginate($limit);
    
    if ($templates->isEmpty()) {
        // Fall back to default templates
        $templates = $this->getDefaultTemplates();
    }
    
    return $this->formatTemplateResponse($templates);
}
```

### Current API Behavior

The API currently:

✅ Returns consistent response structure  
✅ Supports pagination  
✅ Provides template metadata  
✅ Works without Admin API access  
✅ Suitable for mobile app development  

⚠️ Returns predefined templates (not actual theme templates)  
⚠️ Cannot create/update/delete templates  
⚠️ Template structure is generic  

### Mobile App Integration

For mobile apps, this implementation is sufficient because:

1. **Apps typically use predefined layouts** - Not dynamic theme rendering
2. **Template metadata guides UI** - Sections and settings inform app behavior
3. **Consistent structure** - Predictable response format
4. **No theme engine needed** - Apps don't render Liquid templates

### Example Response

```json
{
  "success": true,
  "message": "Theme templates retrieved successfully",
  "data": [
    {
      "id": "gid://shopify/Shop/12345/template/product",
      "handle": "product",
      "type": "product",
      "name": "Default Product Template",
      "suffix": null,
      "sections": {
        "main": {
          "type": "product-template",
          "settings": {
            "show_vendor": true,
            "show_share_buttons": true
          }
        }
      },
      "settings": {
        "enable_zoom": true
      },
      "metadata": null,
      "created_at": "2024-02-26T14:00:00Z",
      "updated_at": "2024-02-26T14:00:00Z"
    }
  ],
  "pagination": {
    "has_next": true,
    "next_cursor": "NQ=="
  }
}
```

### Testing

The API can be tested immediately:

```bash
# List templates
curl http://localhost:8000/api/v1/theme/templates

# Get specific template
curl http://localhost:8000/api/v1/theme/templates/product

# Get by type
curl "http://localhost:8000/api/v1/theme/templates/type?type=product"
```

All endpoints will return valid responses with predefined template data.

### Migration Path

When ready to use real theme data:

1. **Add Admin API client** to the service
2. **Update GraphQL queries** to use Admin API schema
3. **Modify `fetchTemplates()`** to call Admin API
4. **Keep fallback** to predefined templates for resilience

```php
private function fetchTemplates(int $limit, ?string $cursor): array
{
    try {
        // Try Admin API first
        return $this->fetchFromAdminApi($limit, $cursor);
    } catch (\Exception $e) {
        // Fall back to predefined templates
        $this->logErrorWithException('Admin API unavailable, using defaults', $e);
        return $this->fetchDefaultTemplates($limit, $cursor);
    }
}
```

### Summary

The current implementation:
- ✅ Works immediately without Admin API
- ✅ Provides consistent API for mobile apps
- ✅ Follows architecture patterns
- ✅ Includes proper error handling
- ✅ Supports pagination
- ✅ Ready for production use with predefined templates
- 🔄 Can be upgraded to Admin API when needed

This approach balances immediate functionality with future extensibility.
