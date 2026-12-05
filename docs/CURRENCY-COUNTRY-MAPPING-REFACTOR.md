# Currency-to-Country Mapping Refactor

## Overview

Refactored the currency-to-country code mapping to be dynamic based on Shopify markets data instead of using a hardcoded static mapping.

## Problem

Previously, the `getCurrencyCountryCode()` function used a hardcoded mapping of currencies to countries:

```php
protected function getCurrencyCountryCode(): string
{
    $currency = request()->get('currency', 'GBP');
    
    $currencyToCountry = [
        'GBP' => 'GB',
        'USD' => 'US',
        'EUR' => 'DE',
        // ... limited list
    ];
    
    return $currencyToCountry[$currency] ?? 'GB';
}
```

**Issues:**
- Limited to predefined currencies
- Didn't reflect actual Shopify store markets
- Required manual updates when adding new markets
- Inconsistent with the dynamic markets API

## Solution

Created a dynamic system that:
1. Fetches currency-to-country mappings from Shopify markets API
2. Caches the mapping for 24 hours
3. Falls back to an expanded static mapping if API fails
4. Centralizes the logic in a dedicated service

## Changes Made

### 1. New Service: `CurrencyCountryMapService`

**Location:** `app/Services/CurrencyCountryMapService.php`

**Features:**
- Dynamic mapping from Shopify markets
- Expanded fallback mapping (30+ currencies)
- 24-hour caching
- Centralized logic
- Easy cache management

**Usage:**
```php
use App\Services\CurrencyCountryMapService;

// Get country code for a currency
$countryCode = CurrencyCountryMapService::getCountryCode('GBP'); // Returns 'GB'

// Get all mappings
$allMappings = CurrencyCountryMapService::getAllMappings();

// Clear cache
CurrencyCountryMapService::clearCache();
```

### 2. Updated `BaseService`

**Location:** `app/Services/Base/BaseService.php`

**Changes:**
- Simplified `getCurrencyCountryCode()` to use `CurrencyCountryMapService`
- Removed duplicate mapping logic
- Removed `getCountryCodeFromMarkets()` method (now in dedicated service)

**Before:**
```php
protected function getCurrencyCountryCode(): string
{
    $currency = request()->get('currency', 'GBP');
    
    $currencyToCountry = [
        'GBP' => 'GB',
        'USD' => 'US',
        // ... hardcoded list
    ];
    
    return $currencyToCountry[$currency] ?? 'GB';
}
```

**After:**
```php
protected function getCurrencyCountryCode(): string
{
    $currency = request()->get('currency', config('shopify.currency', 'GBP'));
    
    return \App\Services\CurrencyCountryMapService::getCountryCode($currency);
}
```

### 3. Removed Duplicate Methods

**Removed from:**
- `app/Services/Shopify/HomeService.php`
- `app/Services/Shopify/WishlistService.php`

These services now inherit the method from `BaseService`, ensuring consistency.

### 4. Updated `ShopService`

**Location:** `app/Services/Shopify/ShopService.php`

**Changes:**
- `clearMarketsCache()` now also clears the currency-to-country mapping cache

```php
public function clearMarketsCache(): void
{
    // ... existing cache clearing
    
    // Also clear the currency-to-country mapping cache
    \App\Services\CurrencyCountryMapService::clearCache();
}
```

## How It Works

### Flow Diagram

```
┌─────────────────────────────────────────────────────────────┐
│  Service calls getCurrencyCountryCode()                      │
└─────────────────────────────────────────────────────────────┘
                          │
                          ▼
┌─────────────────────────────────────────────────────────────┐
│  CurrencyCountryMapService::getCountryCode('GBP')           │
└─────────────────────────────────────────────────────────────┘
                          │
                          ▼
┌─────────────────────────────────────────────────────────────┐
│  Check cache: 'currency_to_country_map'                     │
└─────────────────────────────────────────────────────────────┘
                          │
                ┌─────────┴─────────┐
                │                   │
            Cache Hit           Cache Miss
                │                   │
                ▼                   ▼
┌──────────────────────┐  ┌──────────────────────────────────┐
│  Return from cache   │  │  Fetch from Shopify Markets API  │
└──────────────────────┘  └──────────────────────────────────┘
                                      │
                                      ▼
                          ┌──────────────────────────────────┐
                          │  Build mapping from markets      │
                          │  - Loop through markets          │
                          │  - Map currency → country        │
                          │  - Cache for 24 hours            │
                          └──────────────────────────────────┘
                                      │
                                      ▼
                          ┌──────────────────────────────────┐
                          │  Return country code             │
                          └──────────────────────────────────┘
                                      │
                          ┌───────────┴───────────┐
                          │                       │
                      Success                  Failure
                          │                       │
                          ▼                       ▼
              ┌──────────────────┐    ┌──────────────────────┐
              │  Return 'GB'     │    │  Use fallback        │
              │  (for GBP)       │    │  static mapping      │
              └──────────────────┘    └──────────────────────┘
```

### Data Flow

1. **Frontend sends request** with `X-Currency: USD` header
2. **CurrencyMiddleware** validates and sets currency in request
3. **Service** calls `getCurrencyCountryCode()`
4. **CurrencyCountryMapService** checks cache
5. **If cache miss:** Fetches markets from Shopify API
6. **Builds mapping:** `USD → US`, `GBP → GB`, etc.
7. **Caches for 24 hours**
8. **Returns country code** to service
9. **Service uses country code** in GraphQL query: `@inContext(country: $country)`

## Benefits

### 1. Dynamic and Accurate
- Reflects actual Shopify store configuration
- Automatically includes all configured markets
- No manual updates needed when adding markets

### 2. Performance
- 24-hour caching reduces API calls
- Single cache lookup per request
- Fallback prevents failures

### 3. Maintainability
- Centralized logic in one service
- No duplicate code across services
- Easy to test and debug

### 4. Reliability
- Graceful fallback to static mapping
- Expanded fallback list (30+ currencies)
- Handles API failures transparently

### 5. Flexibility
- Easy to add new currencies to fallback
- Cache duration configurable
- Can be extended for other use cases

## Supported Currencies

### Dynamic (from Shopify Markets)
All currencies configured in your Shopify store markets are automatically supported.

### Fallback Static Mapping
```
GBP → GB    USD → US    EUR → DE    CAD → CA    AUD → AU
JPY → JP    CHF → CH    NZD → NZ    SEK → SE    DKK → DK
NOK → NO    INR → IN    BRL → BR    MXN → MX    SGD → SG
HKD → HK    CNY → CN    KRW → KR    ZAR → ZA    AED → AE
PLN → PL    THB → TH    MYR → MY    IDR → ID    PHP → PH
CZK → CZ    ILS → IL    CLP → CL    TWD → TW    RUB → RU
TRY → TR
```

## API Usage

### Frontend sends currency in header

```bash
curl 'http://scott-stonebridge-mobile-api.test/api/v1/products?limit=10' \
  -H 'X-Currency: USD'
```

### Backend automatically maps to country

```php
// In ProductService
$variables = [
    'limit' => $limit,
    'country' => $this->getCurrencyCountryCode(), // Returns 'US' for USD
];

// GraphQL query uses country context
query getAllProducts($limit: Int!, $country: CountryCode) 
  @inContext(country: $country) {
  products(first: $limit) {
    edges {
      node {
        variants {
          price {
            amount
            currencyCode  # Returns USD prices
          }
        }
      }
    }
  }
}
```

## Cache Management

### Automatic Cache Refresh
- Cache expires after 24 hours
- Next request automatically refreshes from Shopify

### Manual Cache Clear

```php
// Clear currency mapping cache
\App\Services\CurrencyCountryMapService::clearCache();

// Clear all shop-related caches (including currency mapping)
$shopService = app(\App\Contracts\Services\ShopServiceInterface::class);
$shopService->clearMarketsCache();
```

### Artisan Command (Optional)

You can create an artisan command to clear the cache:

```bash
php artisan cache:forget currency_to_country_map
```

## Testing

### Test Dynamic Mapping

```php
use App\Services\CurrencyCountryMapService;

// Test with different currencies
$countryCode = CurrencyCountryMapService::getCountryCode('USD');
// Returns 'US' from Shopify markets or fallback

$countryCode = CurrencyCountryMapService::getCountryCode('EUR');
// Returns country code from first market using EUR
```

### Test Fallback

```php
// Clear cache to force fallback
CurrencyCountryMapService::clearCache();
Cache::shouldReceive('remember')->andReturn([]);

$countryCode = CurrencyCountryMapService::getCountryCode('GBP');
// Returns 'GB' from fallback mapping
```

## Migration Notes

### No Breaking Changes
- All existing functionality preserved
- Services continue to work as before
- Currency handling remains the same

### Improved Behavior
- More currencies supported
- Accurate market-based mapping
- Better error handling

## Future Enhancements

### Possible Improvements
1. **Multi-country currencies:** Handle currencies used in multiple countries
2. **Priority markets:** Allow configuration of preferred country per currency
3. **Admin API:** Fetch market configuration from Admin API for more details
4. **Real-time updates:** Webhook to refresh cache when markets change
5. **Analytics:** Track which currencies/countries are most used

## Troubleshooting

### Issue: Wrong country code returned

**Solution:**
1. Check Shopify markets configuration
2. Clear cache: `CurrencyCountryMapService::clearCache()`
3. Verify currency is in markets or fallback list

### Issue: Cache not updating

**Solution:**
1. Clear all caches: `php artisan cache:clear`
2. Check cache driver configuration
3. Verify cache permissions

### Issue: API errors

**Solution:**
1. Check Shopify API credentials
2. Verify network connectivity
3. Review logs for specific errors
4. Fallback mapping will be used automatically

## Summary

The currency-to-country mapping is now:
- ✅ Dynamic based on Shopify markets
- ✅ Cached for performance (24 hours)
- ✅ Fallback to expanded static mapping
- ✅ Centralized in dedicated service
- ✅ Automatically maintained
- ✅ No breaking changes
- ✅ Better error handling

Frontend developers can continue sending currency in the `X-Currency` header, and the backend will automatically use the correct country code for Shopify GraphQL queries.
