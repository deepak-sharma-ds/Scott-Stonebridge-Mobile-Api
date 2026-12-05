# Theme Template & Content Strategy

## Understanding the Data Flow

### What You're Getting Now (Template API)
The Template API returns the **structure** of the page:
- Which sections are used
- Section settings and configuration
- Block structure
- Layout order

**This is correct behavior** - Shopify theme templates are JSON configuration files that define the page structure, not the content itself.

### What's Missing (Content)
The actual content (HTML, text, images) comes from:
1. **Page body content** - Retrieved via Storefront API
2. **Section liquid rendering** - Happens on Shopify's servers
3. **Metafields** - Additional structured data
4. **Dynamic content** - Products, collections, etc.

## Solution: Two-Step Data Retrieval

### Step 1: Get Page Content (Storefront API)
Use the existing page query to get the actual content:

```graphql
query getPageDetails($handle: String!) {
  page(handle: $handle) {
    id
    title
    handle
    body              # ← This contains the HTML content
    bodySummary
    onlineStoreUrl
    trackingParameters
    createdAt
    updatedAt
    seo {
      title
      description
    }
  }
}
```

**Endpoint:** `GET /api/v1/content/pages/{handle}`

**Response includes:**
- `body`: HTML content of the page
- `title`: Page title
- `seo`: SEO metadata

### Step 2: Get Template Structure (Template API)
Use the Template API to get the page structure:

**Endpoint:** `GET /api/v1/theme/templates/page.{suffix}`

**Response includes:**
- `sections`: Array of section configurations
- `settings`: Template-level settings
- `order`: Section rendering order

## Implementation Strategy

### Option 1: Separate Calls (Recommended for Mobile Apps)
Mobile apps should make two separate API calls:

1. **Fetch page content first:**
   ```bash
   GET /api/v1/content/pages/truro-psychic-charity
   ```
   Response:
   ```json
   {
     "id": "gid://shopify/Page/123",
     "title": "Truro Psychic Charity",
     "body": "<div>...HTML content...</div>",
     "handle": "truro-psychic-charity"
   }
   ```

2. **Fetch template structure (optional):**
   ```bash
   GET /api/v1/theme/templates/page.truro-psychic-charity
   ```
   Response:
   ```json
   {
     "sections": [...],
     "settings": {...},
     "order": [...]
   }
   ```

**Benefits:**
- Faster initial load (content only)
- Template structure can be cached longer
- Simpler mobile app logic

### Option 2: Combined Endpoint (Future Enhancement)
Create a new endpoint that combines both:

**Endpoint:** `GET /api/v1/pages/{handle}/full`

**Response:**
```json
{
  "page": {
    "id": "gid://shopify/Page/123",
    "title": "Truro Psychic Charity",
    "body": "<div>...HTML content...</div>",
    "handle": "truro-psychic-charity"
  },
  "template": {
    "sections": [...],
    "settings": {...},
    "order": [...]
  }
}
```

## Current API Endpoints

### Content API (Already Exists)
```bash
# Get page content with HTML
GET /api/v1/content/pages/{handle}

# Get blog articles
GET /api/v1/content/blogs/{blog_handle}/articles

# Get specific article
GET /api/v1/content/blogs/{blog_handle}/articles/{article_handle}
```

### Template API (Newly Refactored)
```bash
# Get template structure by handle
GET /api/v1/theme/templates/{handle}

# Get template structure by type
GET /api/v1/theme/templates/by-type?type=page&suffix=about
```

## Mobile App Integration Guide

### Rendering a Page

1. **Fetch page content:**
   ```javascript
   const pageData = await fetch('/api/v1/content/pages/truro-psychic-charity');
   ```

2. **Render the HTML content:**
   ```javascript
   // Use WebView or HTML renderer
   <WebView html={pageData.body} />
   ```

3. **Optional: Fetch template for custom rendering:**
   ```javascript
   const template = await fetch('/api/v1/theme/templates/page.truro-psychic-charity');
   // Use template.sections to customize rendering
   ```

### When to Use Template API

Use the Template API when you need to:
- **Customize section rendering** - Render sections differently in the mobile app
- **Extract specific section data** - Get settings for specific sections
- **Build custom layouts** - Create native mobile layouts based on template structure
- **Cache structure separately** - Cache template structure longer than content

### When to Use Content API

Use the Content API when you need to:
- **Display page content** - Show the actual HTML/text content
- **Render in WebView** - Display Shopify-rendered HTML
- **Get SEO metadata** - Access page titles, descriptions
- **Simple content display** - Just show the page as-is

## Example: Complete Page Rendering

### Scenario: Display "Truro Psychic Charity" Page

```javascript
// 1. Fetch page content
const response = await fetch(
  'http://scott-stonebridge-mobile-api.test/api/v1/content/pages/truro-psychic-charity'
);
const pageData = await response.json();

// 2. Render in mobile app
return (
  <View>
    <Text style={styles.title}>{pageData.data.title}</Text>
    <WebView 
      source={{ html: pageData.data.body }}
      style={styles.content}
    />
  </View>
);
```

### Scenario: Custom Native Rendering

```javascript
// 1. Fetch page content
const pageResponse = await fetch('/api/v1/content/pages/truro-psychic-charity');
const pageData = await pageResponse.json();

// 2. Fetch template structure
const templateResponse = await fetch('/api/v1/theme/templates/page.truro-psychic-charity');
const template = await templateResponse.json();

// 3. Render sections natively
return (
  <ScrollView>
    <Text style={styles.title}>{pageData.data.title}</Text>
    
    {template.data.sections.map(section => {
      switch(section.type) {
        case 'custom-section':
          return <CustomSection data={section} />;
        case 'main-page':
          return <WebView html={pageData.data.body} />;
        default:
          return null;
      }
    })}
  </ScrollView>
);
```

## Important Notes

### Template API Limitations
- **No HTML content** - Templates only contain structure/configuration
- **No rendered output** - Liquid rendering happens on Shopify servers
- **Section settings only** - You get settings, not the rendered result

### Content API Capabilities
- **HTML content** - Fully rendered HTML from Shopify
- **SEO metadata** - Titles, descriptions
- **Page metadata** - Created/updated dates, handles

### Why This Design?
This separation follows Shopify's architecture:
- **Templates** = Structure (JSON files in theme)
- **Content** = Data (stored in Shopify database)
- **Rendering** = Liquid processing (happens on Shopify servers)

## Recommendations

### For Most Mobile Apps
**Use Content API only** - The HTML content in the `body` field is sufficient for most use cases.

```bash
GET /api/v1/content/pages/{handle}
```

### For Advanced Custom Rendering
**Use both APIs** - Fetch content for data, template for structure.

```bash
GET /api/v1/content/pages/{handle}
GET /api/v1/theme/templates/page.{suffix}
```

### For Simple Display
**Just use WebView** - Render the page HTML directly without parsing template structure.

## Testing

### Test Page Content
```bash
curl --location 'http://scott-stonebridge-mobile-api.test/api/v1/content/pages/truro-psychic-charity' \
--header 'Accept: application/json' \
--header 'X-Currency: GBP'
```

### Test Template Structure
```bash
curl --location 'http://scott-stonebridge-mobile-api.test/api/v1/theme/templates/page.truro-psychic-charity' \
--header 'Accept: application/json' \
--header 'X-Currency: GBP'
```

## Summary

The Template API is working correctly - it returns the template structure as designed. To get the actual page content (HTML, text), use the Content API's page endpoint. For most mobile app use cases, the Content API alone is sufficient.
