# Mobile App Migration Guide

## Overview

This guide helps mobile app developers migrate to the refactored Laravel Shopify Middleware API. The refactoring introduces enterprise patterns, improved performance, and better maintainability while maintaining backward compatibility.

## What's Changed

### Architecture Improvements

1. **Stateless Design**: No business data stored in Laravel database
2. **Layered Architecture**: Clear separation of concerns (Controllers → Services → Clients)
3. **Type Safety**: DTOs for all data transfers
4. **Standardized Responses**: Consistent response format across all endpoints
5. **Enhanced Logging**: Correlation IDs for request tracking
6. **Performance**: Intelligent caching with currency support
7. **Error Handling**: Comprehensive error responses with proper status codes

### What Stays the Same

✅ **API Endpoint Paths**: All existing endpoints remain unchanged  
✅ **Request Parameters**: Same request structure and validation  
✅ **Response Data**: Core response data structure preserved  
✅ **Authentication**: Same Shopify customer access token approach  
✅ **Business Logic**: All existing functionality maintained  

---

## Breaking Changes

### ⚠️ Response Format Enhancement

The response structure has been enhanced with additional metadata. While the core `data` field remains the same, new fields have been added.

**Before:**
```json
{
  "success": true,
  "data": {
    "products": [...]
  }
}
```

**After:**
```json
{
  "success": true,
  "message": "Products retrieved successfully",
  "data": {
    "products": [...]
  },
  "meta": {
    "correlation_id": "550e8400-e29b-41d4-a716-446655440000",
    "timestamp": "2025-01-20T10:30:00Z",
    "version": "v1"
  }
}
```

**Migration Action:**
- ✅ **No changes required** if you only access `response.data`
- ⚠️ **Update parsers** if you validate exact response structure
- 💡 **Recommended**: Use `meta.correlation_id` for debugging

---

### ⚠️ GraphQL Internal Fields Removed

Shopify internal fields are now removed from responses for cleaner data.

**Removed Fields:**
- `__typename`
- `edges` (flattened to arrays)
- `nodes` (flattened to arrays)
- Internal Shopify metadata

**Migration Action:**
- ✅ **No changes required** if you use standard fields
- ⚠️ **Update code** if you access `edges` or `nodes` directly
- 💡 **Benefit**: Simpler data structures, less parsing needed

---

## Migration Steps

### Step 1: Update Response Parsing

If your app validates response structure strictly, update to handle new fields:

**Swift Example:**
```swift
// Before
struct ProductResponse: Codable {
    let success: Bool
    let data: ProductData
}

// After
struct ProductResponse: Codable {
    let success: Bool
    let message: String
    let data: ProductData
    let meta: ResponseMeta
}

struct ResponseMeta: Codable {
    let correlationId: String
    let timestamp: String
    let version: String
    
    enum CodingKeys: String, CodingKey {
        case correlationId = "correlation_id"
        case timestamp
        case version
    }
}
```

**Kotlin Example:**
```kotlin
// Before
data class ProductResponse(
    val success: Boolean,
    val data: ProductData
)

// After
data class ProductResponse(
    val success: Boolean,
    val message: String,
    val data: ProductData,
    val meta: ResponseMeta
)

data class ResponseMeta(
    @SerializedName("correlation_id") val correlationId: String,
    val timestamp: String,
    val version: String
)
```

---

### Step 2: Add Currency Header Support

The API now supports multi-currency through headers:

**Swift Example:**
```swift
func fetchProducts(currency: String = "GBP") async throws -> [Product] {
    var request = URLRequest(url: URL(string: "\(baseURL)/api/v1/products")!)
    request.setValue("application/json", forHTTPHeaderField: "Accept")
    request.setValue(currency, forHTTPHeaderField: "X-Currency")
    
    let (data, _) = try await URLSession.shared.data(for: request)
    let response = try JSONDecoder().decode(ProductResponse.self, from: data)
    return response.data.products
}
```

**Kotlin Example:**
```kotlin
suspend fun fetchProducts(currency: String = "GBP"): List<Product> {
    val response = httpClient.get("$baseURL/api/v1/products") {
        header("Accept", "application/json")
        header("X-Currency", currency)
    }
    return response.body<ProductResponse>().data.products
}
```

---

### Step 3: Implement Correlation ID Tracking

Use correlation IDs for better debugging and support:

**Swift Example:**
```swift
func makeRequest<T: Decodable>(
    _ endpoint: String,
    correlationId: String? = nil
) async throws -> T {
    var request = URLRequest(url: URL(string: "\(baseURL)\(endpoint)")!)
    request.setValue("application/json", forHTTPHeaderField: "Accept")
    
    // Add correlation ID
    let cid = correlationId ?? UUID().uuidString
    request.setValue(cid, forHTTPHeaderField: "X-Correlation-ID")
    
    do {
        let (data, response) = try await URLSession.shared.data(for: request)
        
        // Log correlation ID for debugging
        if let httpResponse = response as? HTTPURLResponse,
           let serverCid = httpResponse.value(forHTTPHeaderField: "X-Correlation-ID") {
            print("Request correlation ID: \(serverCid)")
        }
        
        return try JSONDecoder().decode(T.self, from: data)
    } catch {
        print("Request failed with correlation ID: \(cid)")
        throw error
    }
}
```

**Kotlin Example:**
```kotlin
suspend fun <T> makeRequest(
    endpoint: String,
    correlationId: String? = null,
    block: HttpRequestBuilder.() -> Unit = {}
): T {
    val cid = correlationId ?: UUID.randomUUID().toString()
    
    return try {
        httpClient.request("$baseURL$endpoint") {
            header("Accept", "application/json")
            header("X-Correlation-ID", cid)
            block()
        }.body()
    } catch (e: Exception) {
        Log.e("API", "Request failed with correlation ID: $cid", e)
        throw e
    }
}
```

---

### Step 4: Update Error Handling

Enhanced error responses with proper status codes and error codes:

**Swift Example:**
```swift
enum APIError: Error {
    case unauthorized
    case notFound
    case validationError(message: String)
    case rateLimitExceeded
    case serverError
    case unknown
}

func handleAPIError(_ response: HTTPURLResponse, data: Data) -> APIError {
    guard let errorResponse = try? JSONDecoder().decode(ErrorResponse.self, from: data) else {
        return .unknown
    }
    
    switch response.statusCode {
    case 401:
        return .unauthorized
    case 404:
        return .notFound
    case 422:
        return .validationError(message: errorResponse.message)
    case 429:
        return .rateLimitExceeded
    case 500...599:
        return .serverError
    default:
        return .unknown
    }
}

struct ErrorResponse: Codable {
    let success: Bool
    let message: String
    let meta: ResponseMeta
}
```

**Kotlin Example:**
```kotlin
sealed class APIError : Exception() {
    object Unauthorized : APIError()
    object NotFound : APIError()
    data class ValidationError(override val message: String) : APIError()
    object RateLimitExceeded : APIError()
    object ServerError : APIError()
    object Unknown : APIError()
}

fun handleAPIError(response: HttpResponse): APIError {
    return when (response.status.value) {
        401 -> APIError.Unauthorized
        404 -> APIError.NotFound
        422 -> {
            val errorResponse = response.body<ErrorResponse>()
            APIError.ValidationError(errorResponse.message)
        }
        429 -> APIError.RateLimitExceeded
        in 500..599 -> APIError.ServerError
        else -> APIError.Unknown
    }
}

@Serializable
data class ErrorResponse(
    val success: Boolean,
    val message: String,
    val meta: ResponseMeta
)
```

---

### Step 5: Implement Rate Limit Handling

The API now includes rate limiting. Handle 429 responses:

**Swift Example:**
```swift
func fetchWithRetry<T: Decodable>(
    _ endpoint: String,
    maxRetries: Int = 3
) async throws -> T {
    var retryCount = 0
    
    while retryCount < maxRetries {
        do {
            return try await makeRequest(endpoint)
        } catch let error as APIError {
            if case .rateLimitExceeded = error {
                retryCount += 1
                if retryCount < maxRetries {
                    // Exponential backoff
                    let delay = pow(2.0, Double(retryCount))
                    try await Task.sleep(nanoseconds: UInt64(delay * 1_000_000_000))
                    continue
                }
            }
            throw error
        }
    }
    
    throw APIError.rateLimitExceeded
}
```

**Kotlin Example:**
```kotlin
suspend fun <T> fetchWithRetry(
    endpoint: String,
    maxRetries: Int = 3,
    block: suspend () -> T
): T {
    var retryCount = 0
    
    while (retryCount < maxRetries) {
        try {
            return block()
        } catch (e: APIError.RateLimitExceeded) {
            retryCount++
            if (retryCount < maxRetries) {
                // Exponential backoff
                val delay = 2.0.pow(retryCount.toDouble()).toLong() * 1000
                delay(delay)
                continue
            }
            throw e
        }
    }
    
    throw APIError.RateLimitExceeded
}
```

---

## Feature-Specific Migration

### Products

**No changes required** - All product endpoints work identically.

**Enhancements:**
- Currency-specific pricing via `X-Currency` header
- Cleaner response structure (no GraphQL internals)
- Better error messages

---

### Cart Management

**No changes required** - Cart flow remains the same.

**Guest Cart Flow:**
```swift
// 1. Create cart
let cart = try await createCart()
// Store cart.id locally

// 2. Add items
let updatedCart = try await addToCart(cartId: cart.id, variantId: "...", quantity: 2)

// 3. Update items
let cart = try await updateCartItem(cartId: cart.id, lineId: "...", quantity: 3)

// 4. Remove items
let cart = try await removeCartItem(cartId: cart.id, lineId: "...")

// 5. Checkout
// Use cart.checkout_url
```

**Authenticated Cart Flow:**
```swift
// After login, associate cart with customer
let accessToken = try await login(email: "...", password: "...")

// Cart automatically associates with customer on next operation
let cart = try await addToCart(
    cartId: cart.id,
    variantId: "...",
    quantity: 1,
    accessToken: accessToken
)
```

---

### Authentication

**No changes required** - Auth flow remains the same.

**Flow:**
```swift
// 1. Login
let response = try await login(email: "user@example.com", password: "password")
let accessToken = response.data.accessToken

// 2. Store token securely
KeychainHelper.save(accessToken, for: "shopify_access_token")

// 3. Use token for authenticated requests
let customer = try await getCurrentCustomer(accessToken: accessToken)

// 4. Include in headers
request.setValue("Bearer \(accessToken)", forHTTPHeaderField: "Authorization")
```

---

### Orders

**No changes required** - Order endpoints work identically.

**Enhancements:**
- Better pagination support
- Cleaner response structure
- Improved error handling

---

## Testing Your Migration

### 1. Test Response Parsing

```swift
func testResponseParsing() async throws {
    let response = try await fetchProducts()
    
    // Verify new fields exist
    XCTAssertNotNil(response.meta.correlationId)
    XCTAssertNotNil(response.meta.timestamp)
    XCTAssertEqual(response.meta.version, "v1")
    
    // Verify data structure unchanged
    XCTAssertFalse(response.data.products.isEmpty)
}
```

### 2. Test Currency Support

```swift
func testCurrencySupport() async throws {
    let gbpProducts = try await fetchProducts(currency: "GBP")
    let usdProducts = try await fetchProducts(currency: "USD")
    
    // Verify currency in response
    XCTAssertEqual(gbpProducts.first?.variants.first?.currency, "GBP")
    XCTAssertEqual(usdProducts.first?.variants.first?.currency, "USD")
}
```

### 3. Test Error Handling

```swift
func testErrorHandling() async throws {
    do {
        _ = try await fetchProduct(handle: "nonexistent")
        XCTFail("Should throw error")
    } catch let error as APIError {
        XCTAssertEqual(error, .notFound)
    }
}
```

### 4. Test Rate Limiting

```swift
func testRateLimiting() async throws {
    // Make many requests quickly
    let requests = (0..<100).map { _ in
        fetchProducts()
    }
    
    // Should handle rate limits gracefully
    let results = try await withThrowingTaskGroup(of: ProductResponse.self) { group in
        for request in requests {
            group.addTask { try await request }
        }
        
        var responses: [ProductResponse] = []
        for try await response in group {
            responses.append(response)
        }
        return responses
    }
    
    XCTAssertEqual(results.count, 100)
}
```

---

## Rollback Plan

If issues arise during migration:

### Option 1: Gradual Migration
- Keep old parsing logic alongside new
- Feature flag to switch between old/new
- Monitor error rates

### Option 2: Quick Rollback
- Revert to previous API version
- Contact support team
- Provide correlation IDs for debugging

---

## Performance Improvements

### Caching
The API now implements intelligent caching:
- Product data: 15 minutes
- Collection data: 30 minutes
- Cart data: 1 hour

**Impact:** Faster response times, reduced Shopify API usage

### Connection Pooling
HTTP connections are pooled and reused.

**Impact:** Lower latency, better performance

### Retry Logic
Automatic retry with exponential backoff for transient failures.

**Impact:** Better reliability, fewer failed requests

---

## Support and Resources

### Documentation
- **API Documentation**: `/docs/API-Documentation.md`
- **Configuration Guide**: `/docs/Configuration-Guide.md`
- **Testing Guide**: `/docs/Testing-Guide.md`

### Getting Help
- **Email**: api-support@yourdomain.com
- **Slack**: #mobile-api-support
- **Issues**: GitHub Issues

### Monitoring
- **Status Page**: https://status.yourdomain.com
- **Correlation IDs**: Include in all support requests

---

## Checklist

Before deploying to production:

- [ ] Update response parsing to handle new fields
- [ ] Add currency header support
- [ ] Implement correlation ID tracking
- [ ] Update error handling for new status codes
- [ ] Add rate limit retry logic
- [ ] Test all critical user flows
- [ ] Update logging to include correlation IDs
- [ ] Test with different currencies
- [ ] Verify guest and authenticated flows
- [ ] Load test with production-like traffic
- [ ] Update monitoring and alerts
- [ ] Train support team on new features
- [ ] Document any custom changes

---

## Timeline

**Recommended Migration Timeline:**

- **Week 1**: Update response parsing, add tests
- **Week 2**: Implement currency support, correlation IDs
- **Week 3**: Update error handling, rate limiting
- **Week 4**: Integration testing, QA
- **Week 5**: Beta testing with select users
- **Week 6**: Production rollout

---

## FAQ

**Q: Do I need to update my app immediately?**  
A: No, the API maintains backward compatibility. However, we recommend migrating to take advantage of new features.

**Q: Will old apps break?**  
A: No, core functionality remains unchanged. Only enhanced features require updates.

**Q: How do I test the new API?**  
A: Use the staging environment: `https://staging-api.yourdomain.com`

**Q: What if I encounter issues?**  
A: Contact support with correlation IDs from failed requests.

**Q: Are there any performance impacts?**  
A: Performance is improved due to caching and connection pooling.

**Q: How do I handle rate limits?**  
A: Implement exponential backoff retry logic (see examples above).

**Q: Can I use both old and new response formats?**  
A: Yes, the new format is backward compatible. Access `response.data` as before.

**Q: What about webhooks?**  
A: Webhooks are unchanged and continue to work as before.
