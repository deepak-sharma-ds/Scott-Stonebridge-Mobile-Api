# Product API Pagination Guide

## Overview
The Products API now supports cursor-based pagination for efficient data fetching.

## Endpoints with Pagination

### 1. Get All Products
**Endpoint:** `GET /api/v1/products`

**Query Parameters:**
- `limit` (optional, default: 20) - Number of products per page
- `cursor` (optional) - Pagination cursor for next page
- `sort_key` (optional, default: TITLE) - Sort field (TITLE, PRICE, CREATED_AT, etc.)
- `reverse` (optional, default: false) - Reverse sort order
- `query` (optional) - Filter products by search query
- `tag` (optional) - Filter products by tag

**Example Request:**
```bash
curl 'http://scott-stonebridge-mobile-api.test/api/v1/products?limit=10&sort_key=TITLE'
```

**Response Structure:**
```json
{
  "success": true,
  "message": "Products fetched successfully",
  "data": {
    "products": [
      {
        "id": "gid://shopify/Product/123",
        "title": "Product Name",
        "handle": "product-handle",
        "description": "Product description",
        "vendor": "Vendor Name",
        "product_type": "Type",
        "tags": ["tag1", "tag2"],
        "available_for_sale": true,
        "images": [...],
        "variants": [...],
        "options": [...],
        "published_at": "2024-01-01T00:00:00Z",
        "updated_at": "2024-01-01T00:00:00Z"
      }
    ]
  },
  "meta": {
    "correlation_id": "uuid",
    "timestamp": "2024-01-01T00:00:00Z",
    "version": "v1",
    "pagination": {
      "has_more": true,
      "next_cursor": "eyJsYXN0X2lkIjoiZ2lkOi8vc2hvcGlmeS9Qcm9kdWN0LzEyMzQ1Njc4OTAiLCJsYXN0X3ZhbHVlIjoiUHJvZHVjdCBUaXRsZSJ9"
    }
  }
}
```

### 2. Search Products
**Endpoint:** `GET /api/v1/products/search`

**Query Parameters:**
- `query` (required) - Search query string
- `limit` (optional, default: 20) - Number of products per page
- `cursor` (optional) - Pagination cursor for next page

**Example Request:**
```bash
curl 'http://scott-stonebridge-mobile-api.test/api/v1/products/search?query=blue&limit=10'
```

**Response Structure:** Same as Get All Products

## Frontend Implementation

### JavaScript/TypeScript Example

```javascript
class ProductAPI {
  constructor(baseURL) {
    this.baseURL = baseURL;
  }

  async getProducts(options = {}) {
    const params = new URLSearchParams({
      limit: options.limit || 10,
      sort_key: options.sortKey || 'TITLE',
      reverse: options.reverse || false,
      ...(options.cursor && { cursor: options.cursor }),
      ...(options.query && { query: options.query }),
      ...(options.tag && { tag: options.tag })
    });

    const response = await fetch(`${this.baseURL}/api/v1/products?${params}`);
    const data = await response.json();
    
    return {
      products: data.data.products,
      hasMore: data.meta.pagination.has_more,
      nextCursor: data.meta.pagination.next_cursor
    };
  }

  async searchProducts(query, options = {}) {
    const params = new URLSearchParams({
      query,
      limit: options.limit || 10,
      ...(options.cursor && { cursor: options.cursor })
    });

    const response = await fetch(`${this.baseURL}/api/v1/products/search?${params}`);
    const data = await response.json();
    
    return {
      products: data.data.products,
      hasMore: data.meta.pagination.has_more,
      nextCursor: data.meta.pagination.next_cursor
    };
  }
}

// Usage Example
const api = new ProductAPI('http://scott-stonebridge-mobile-api.test');

// Initial load
let result = await api.getProducts({ limit: 10 });
console.log('Products:', result.products);

// Load next page
if (result.hasMore) {
  result = await api.getProducts({ 
    limit: 10, 
    cursor: result.nextCursor 
  });
  console.log('More products:', result.products);
}
```

### React Hook Example

```javascript
import { useState, useEffect } from 'react';

function useProducts(limit = 10) {
  const [products, setProducts] = useState([]);
  const [loading, setLoading] = useState(false);
  const [hasMore, setHasMore] = useState(false);
  const [cursor, setCursor] = useState(null);

  const loadProducts = async (nextCursor = null) => {
    setLoading(true);
    try {
      const params = new URLSearchParams({
        limit,
        ...(nextCursor && { cursor: nextCursor })
      });

      const response = await fetch(
        `http://scott-stonebridge-mobile-api.test/api/v1/products?${params}`
      );
      const data = await response.json();

      if (nextCursor) {
        // Append to existing products
        setProducts(prev => [...prev, ...data.data.products]);
      } else {
        // Replace products (initial load)
        setProducts(data.data.products);
      }

      setHasMore(data.meta.pagination.has_more);
      setCursor(data.meta.pagination.next_cursor);
    } catch (error) {
      console.error('Failed to load products:', error);
    } finally {
      setLoading(false);
    }
  };

  const loadMore = () => {
    if (hasMore && !loading) {
      loadProducts(cursor);
    }
  };

  useEffect(() => {
    loadProducts();
  }, []);

  return { products, loading, hasMore, loadMore };
}

// Component usage
function ProductList() {
  const { products, loading, hasMore, loadMore } = useProducts(10);

  return (
    <div>
      {products.map(product => (
        <div key={product.id}>{product.title}</div>
      ))}
      
      {loading && <div>Loading...</div>}
      
      {hasMore && !loading && (
        <button onClick={loadMore}>Load More</button>
      )}
    </div>
  );
}
```

### Infinite Scroll Example

```javascript
import { useEffect, useRef } from 'react';

function useInfiniteScroll(callback, hasMore) {
  const observer = useRef();
  const lastElementRef = useRef();

  useEffect(() => {
    if (observer.current) observer.current.disconnect();

    observer.current = new IntersectionObserver(entries => {
      if (entries[0].isIntersecting && hasMore) {
        callback();
      }
    });

    if (lastElementRef.current) {
      observer.current.observe(lastElementRef.current);
    }

    return () => {
      if (observer.current) observer.current.disconnect();
    };
  }, [callback, hasMore]);

  return lastElementRef;
}

// Component usage
function InfiniteProductList() {
  const { products, loading, hasMore, loadMore } = useProducts(20);
  const lastProductRef = useInfiniteScroll(loadMore, hasMore);

  return (
    <div>
      {products.map((product, index) => {
        const isLast = index === products.length - 1;
        return (
          <div 
            key={product.id} 
            ref={isLast ? lastProductRef : null}
          >
            {product.title}
          </div>
        );
      })}
      
      {loading && <div>Loading more products...</div>}
    </div>
  );
}
```

## Pagination Fields

### `has_more` (boolean)
Indicates whether there are more products available to fetch.
- `true` - More products available, use `next_cursor` to fetch them
- `false` - No more products available

### `next_cursor` (string|null)
Opaque cursor string to fetch the next page of results.
- Pass this value as the `cursor` parameter in your next request
- `null` when `has_more` is `false`

## Best Practices

1. **Always check `has_more`** before attempting to load more products
2. **Store the cursor** from the previous response to fetch the next page
3. **Don't modify the cursor** - treat it as an opaque string
4. **Handle loading states** to prevent duplicate requests
5. **Implement error handling** for network failures
6. **Consider caching** to improve performance
7. **Use appropriate page sizes** - balance between performance and UX (10-50 items recommended)

## Notes

- Cursors are opaque strings and should not be parsed or modified
- Cursors may expire after a certain time period
- The same cursor can be reused multiple times
- Pagination is consistent with Shopify's GraphQL API cursor-based pagination
