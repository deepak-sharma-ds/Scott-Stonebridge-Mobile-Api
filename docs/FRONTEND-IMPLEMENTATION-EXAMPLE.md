# Frontend Implementation Example

## Quick Start

### 1. Basic Fetch with Pagination

```javascript
async function fetchProducts(cursor = null) {
  const url = new URL('http://scott-stonebridge-mobile-api.test/api/v1/products');
  url.searchParams.append('limit', '10');
  url.searchParams.append('sort_key', 'TITLE');
  
  if (cursor) {
    url.searchParams.append('cursor', cursor);
  }
  
  const response = await fetch(url);
  const json = await response.json();
  
  return {
    products: json.data.products,
    hasMore: json.meta.pagination.has_more,
    nextCursor: json.meta.pagination.next_cursor
  };
}

// Usage
const page1 = await fetchProducts();
console.log('First page:', page1.products);

if (page1.hasMore) {
  const page2 = await fetchProducts(page1.nextCursor);
  console.log('Second page:', page2.products);
}
```

### 2. React Component with "Load More" Button

```jsx
import { useState, useEffect } from 'react';

function ProductList() {
  const [products, setProducts] = useState([]);
  const [loading, setLoading] = useState(false);
  const [hasMore, setHasMore] = useState(false);
  const [cursor, setCursor] = useState(null);

  const fetchProducts = async (nextCursor = null) => {
    setLoading(true);
    
    const url = new URL('http://scott-stonebridge-mobile-api.test/api/v1/products');
    url.searchParams.append('limit', '10');
    if (nextCursor) url.searchParams.append('cursor', nextCursor);
    
    try {
      const response = await fetch(url);
      const json = await response.json();
      
      if (nextCursor) {
        // Append to existing products
        setProducts(prev => [...prev, ...json.data.products]);
      } else {
        // Initial load
        setProducts(json.data.products);
      }
      
      setHasMore(json.meta.pagination.has_more);
      setCursor(json.meta.pagination.next_cursor);
    } catch (error) {
      console.error('Failed to fetch products:', error);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchProducts();
  }, []);

  return (
    <div className="product-list">
      <h1>Products</h1>
      
      <div className="products-grid">
        {products.map(product => (
          <div key={product.id} className="product-card">
            <h3>{product.title}</h3>
            <p>{product.description}</p>
            <p className="price">
              {product.variants[0]?.price.amount} {product.variants[0]?.price.currencyCode}
            </p>
          </div>
        ))}
      </div>
      
      {loading && <p>Loading...</p>}
      
      {hasMore && !loading && (
        <button onClick={() => fetchProducts(cursor)}>
          Load More Products
        </button>
      )}
      
      {!hasMore && products.length > 0 && (
        <p>No more products to load</p>
      )}
    </div>
  );
}

export default ProductList;
```

### 3. Vue.js Component

```vue
<template>
  <div class="product-list">
    <h1>Products</h1>
    
    <div class="products-grid">
      <div 
        v-for="product in products" 
        :key="product.id" 
        class="product-card"
      >
        <h3>{{ product.title }}</h3>
        <p>{{ product.description }}</p>
        <p class="price">
          {{ product.variants[0]?.price.amount }} 
          {{ product.variants[0]?.price.currencyCode }}
        </p>
      </div>
    </div>
    
    <p v-if="loading">Loading...</p>
    
    <button 
      v-if="hasMore && !loading" 
      @click="loadMore"
    >
      Load More Products
    </button>
    
    <p v-if="!hasMore && products.length > 0">
      No more products to load
    </p>
  </div>
</template>

<script>
import { ref, onMounted } from 'vue';

export default {
  name: 'ProductList',
  setup() {
    const products = ref([]);
    const loading = ref(false);
    const hasMore = ref(false);
    const cursor = ref(null);
    const baseUrl = 'http://scott-stonebridge-mobile-api.test';

    const fetchProducts = async (nextCursor = null) => {
      loading.value = true;
      
      const url = new URL(`${baseUrl}/api/v1/products`);
      url.searchParams.append('limit', '10');
      if (nextCursor) url.searchParams.append('cursor', nextCursor);
      
      try {
        const response = await fetch(url);
        const json = await response.json();
        
        if (nextCursor) {
          products.value = [...products.value, ...json.data.products];
        } else {
          products.value = json.data.products;
        }
        
        hasMore.value = json.meta.pagination.has_more;
        cursor.value = json.meta.pagination.next_cursor;
      } catch (error) {
        console.error('Failed to fetch products:', error);
      } finally {
        loading.value = false;
      }
    };

    const loadMore = () => {
      if (hasMore.value && !loading.value) {
        fetchProducts(cursor.value);
      }
    };

    onMounted(() => {
      fetchProducts();
    });

    return {
      products,
      loading,
      hasMore,
      loadMore
    };
  }
};
</script>
```

### 4. Angular Component

```typescript
// product-list.component.ts
import { Component, OnInit } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';

interface Product {
  id: string;
  title: string;
  description: string;
  variants: any[];
}

interface ApiResponse {
  success: boolean;
  data: {
    products: Product[];
  };
  meta: {
    pagination: {
      has_more: boolean;
      next_cursor: string | null;
    };
  };
}

@Component({
  selector: 'app-product-list',
  templateUrl: './product-list.component.html'
})
export class ProductListComponent implements OnInit {
  products: Product[] = [];
  loading = false;
  hasMore = false;
  cursor: string | null = null;
  baseUrl = 'http://scott-stonebridge-mobile-api.test';

  constructor(private http: HttpClient) {}

  ngOnInit() {
    this.fetchProducts();
  }

  fetchProducts(nextCursor: string | null = null) {
    this.loading = true;
    
    let params = new HttpParams().set('limit', '10');
    if (nextCursor) {
      params = params.set('cursor', nextCursor);
    }

    this.http.get<ApiResponse>(`${this.baseUrl}/api/v1/products`, { params })
      .subscribe({
        next: (response) => {
          if (nextCursor) {
            this.products = [...this.products, ...response.data.products];
          } else {
            this.products = response.data.products;
          }
          
          this.hasMore = response.meta.pagination.has_more;
          this.cursor = response.meta.pagination.next_cursor;
          this.loading = false;
        },
        error: (error) => {
          console.error('Failed to fetch products:', error);
          this.loading = false;
        }
      });
  }

  loadMore() {
    if (this.hasMore && !this.loading) {
      this.fetchProducts(this.cursor);
    }
  }
}
```

```html
<!-- product-list.component.html -->
<div class="product-list">
  <h1>Products</h1>
  
  <div class="products-grid">
    <div *ngFor="let product of products" class="product-card">
      <h3>{{ product.title }}</h3>
      <p>{{ product.description }}</p>
      <p class="price" *ngIf="product.variants[0]">
        {{ product.variants[0].price.amount }} 
        {{ product.variants[0].price.currencyCode }}
      </p>
    </div>
  </div>
  
  <p *ngIf="loading">Loading...</p>
  
  <button 
    *ngIf="hasMore && !loading" 
    (click)="loadMore()"
  >
    Load More Products
  </button>
  
  <p *ngIf="!hasMore && products.length > 0">
    No more products to load
  </p>
</div>
```

### 5. Mobile (React Native)

```jsx
import React, { useState, useEffect } from 'react';
import {
  View,
  Text,
  FlatList,
  TouchableOpacity,
  ActivityIndicator,
  StyleSheet
} from 'react-native';

const ProductList = () => {
  const [products, setProducts] = useState([]);
  const [loading, setLoading] = useState(false);
  const [hasMore, setHasMore] = useState(false);
  const [cursor, setCursor] = useState(null);

  const fetchProducts = async (nextCursor = null) => {
    if (loading) return;
    
    setLoading(true);
    
    const url = new URL('http://scott-stonebridge-mobile-api.test/api/v1/products');
    url.searchParams.append('limit', '20');
    if (nextCursor) url.searchParams.append('cursor', nextCursor);
    
    try {
      const response = await fetch(url.toString());
      const json = await response.json();
      
      if (nextCursor) {
        setProducts(prev => [...prev, ...json.data.products]);
      } else {
        setProducts(json.data.products);
      }
      
      setHasMore(json.meta.pagination.has_more);
      setCursor(json.meta.pagination.next_cursor);
    } catch (error) {
      console.error('Failed to fetch products:', error);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchProducts();
  }, []);

  const loadMore = () => {
    if (hasMore && !loading) {
      fetchProducts(cursor);
    }
  };

  const renderProduct = ({ item }) => (
    <View style={styles.productCard}>
      <Text style={styles.title}>{item.title}</Text>
      <Text style={styles.description}>{item.description}</Text>
      {item.variants[0] && (
        <Text style={styles.price}>
          {item.variants[0].price.amount} {item.variants[0].price.currencyCode}
        </Text>
      )}
    </View>
  );

  const renderFooter = () => {
    if (!loading) return null;
    return <ActivityIndicator style={styles.loader} />;
  };

  return (
    <FlatList
      data={products}
      renderItem={renderProduct}
      keyExtractor={item => item.id}
      onEndReached={loadMore}
      onEndReachedThreshold={0.5}
      ListFooterComponent={renderFooter}
      contentContainerStyle={styles.container}
    />
  );
};

const styles = StyleSheet.create({
  container: {
    padding: 16,
  },
  productCard: {
    backgroundColor: '#fff',
    padding: 16,
    marginBottom: 12,
    borderRadius: 8,
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.1,
    shadowRadius: 4,
    elevation: 3,
  },
  title: {
    fontSize: 18,
    fontWeight: 'bold',
    marginBottom: 8,
  },
  description: {
    fontSize: 14,
    color: '#666',
    marginBottom: 8,
  },
  price: {
    fontSize: 16,
    fontWeight: '600',
    color: '#007AFF',
  },
  loader: {
    marginVertical: 20,
  },
});

export default ProductList;
```

## Key Points

1. **Always check `has_more`** before loading more data
2. **Pass the `next_cursor`** from the previous response
3. **Handle loading states** to prevent duplicate requests
4. **Append data** for "load more" functionality
5. **Replace data** for initial loads or filters
6. **Treat cursor as opaque** - don't parse or modify it

## Testing Your Implementation

Use the provided test scripts:
- Bash: `./test-pagination.sh`
- PowerShell: `./test-pagination.ps1`

Or test manually:
```bash
# First page
curl 'http://scott-stonebridge-mobile-api.test/api/v1/products?limit=10'

# Next page (use cursor from previous response)
curl 'http://scott-stonebridge-mobile-api.test/api/v1/products?limit=10&cursor=CURSOR_HERE'
```
