# Currency-to-Country Mapping Refactor - Summary

## What Changed?

The currency-to-country code mapping is now **dynamic** instead of hardcoded.

## Before

```php
// Hardcoded mapping in multiple services
protected function getCurrencyCountryCode(): string
{
    $currencyToCountry = [
        'GBP' => 'GB',
        'USD' => 'US',
        'EUR' => 'DE',
        // Only 11 currencies supported
    ];
    
    return $currencyToCountry[$currency] ?? 'GB';
}
```

**Problems:**
- Limited to 11 currencies
- Hardcoded in multiple places
- Didn't reflect actual Shopify markets
- Required code changes to add currencies

## After

```php
// Dynamic mapping from Shopify markets
protected function getCurrencyCountryCode(): string
{
    $currency = request()->get('currency', config('shopify.currency', 'GBP'));
    
    return \App\Services\CurrencyCountryMapService::getCountryCode($currency);
}
```

**Benefits:**
- ✅ Automatically uses all Shopify markets
- ✅ Cached for 24 hours (performance)
- ✅ Fallback to 30+ currencies
- ✅ Centralized in one service
- ✅ No code changes needed for new markets

## Files Modified

1. **Created:** `app/Services/CurrencyCountryMapService.php`
   - New centralized service for currency-to-country mapping
   - Fetches from Shopify markets API
   - 24-hour caching
   - Expanded fallback mapping

2. **Updated:** `app/Services/Base/BaseService.php`
   - Simplified `getCurrencyCountryCode()` to use new service
   - Removed duplicate mapping logic

3. **Updated:** `app/Services/Shopify/HomeService.php`
   - Removed duplicate `getCurrencyCountryCode()` method
   - Now inherits from BaseService

4. **Updated:** `app/Services/Shopify/WishlistService.php`
   - Removed duplicate `getCurrencyCountryCode()` method
   - Now inherits from BaseService

5. **Updated:** `app/Services/Shopify/ShopService.php`
   - `clearMarketsCache()` now also clears currency mapping cache

## How It Works

```
Frontend sends: X-Currency: USD
        ↓
CurrencyMiddleware validates
        ↓
Service calls getCurrencyCountryCode()
        ↓
CurrencyCountryMapService checks cache
        ↓
If cache miss: Fetch from Shopify Markets API
        ↓
Build mapping: USD → US, GBP → GB, etc.
        ↓
Cache for 24 hours
        ↓
Return country code: 'US'
        ↓
GraphQL query: @inContext(country: $country)
        ↓
Shopify returns prices in USD
```

## Frontend Usage (No Changes Required)

```bash
# Send currency in header (same as before)
curl 'http://scott-stonebridge-mobile-api.test/api/v1/products?limit=10' \
  -H 'X-Currency: USD'
```

The backend automatically:
1. Validates currency against Shopify markets
2. Maps currency to country code
3. Uses country code in GraphQL queries
4. Returns prices in requested currency

## Supported Currencies

### Dynamic (from your Shopify store)
All currencies configured in your Shopify markets are automatically supported.

### Fallback (if API fails)
30+ common currencies including:
- GBP, USD, EUR, CAD, AUD
- JPY, CHF, NZD, SEK, DKK, NOK
- INR, BRL, MXN, SGD, HKD, CNY
- KRW, ZAR, AED, PLN, THB, MYR
- IDR, PHP, CZK, ILS, CLP, TWD
- RUB, TRY

## Cache Management

### Automatic
- Cache refreshes every 24 hours
- Transparent to frontend

### Manual
```php
// Clear currency mapping cache
\App\Services\CurrencyCountryMapService::clearCache();

// Or clear all shop caches
$shopService->clearMarketsCache();
```

## Testing

```bash
# Test with different currencies
curl 'http://scott-stonebridge-mobile-api.test/api/v1/products?limit=5' \
  -H 'X-Currency: USD'

curl 'http://scott-stonebridge-mobile-api.test/api/v1/products?limit=5' \
  -H 'X-Currency: EUR'

curl 'http://scott-stonebridge-mobile-api.test/api/v1/products?limit=5' \
  -H 'X-Currency: JPY'
```

## Benefits

1. **Automatic:** No code changes when adding new markets in Shopify
2. **Accurate:** Always reflects your actual store configuration
3. **Fast:** 24-hour caching for performance
4. **Reliable:** Fallback mapping if API fails
5. **Maintainable:** Centralized logic, no duplication
6. **Scalable:** Supports unlimited currencies

## No Breaking Changes

- ✅ All existing functionality preserved
- ✅ Frontend integration unchanged
- ✅ API responses identical
- ✅ Backward compatible

## What Frontend Developers Need to Know

**Nothing changes!** Continue sending currency in the `X-Currency` header as before. The backend now automatically:
- Validates against your actual Shopify markets
- Supports all configured currencies
- Returns accurate prices for each market

## Documentation

- **Full details:** `CURRENCY-COUNTRY-MAPPING-REFACTOR.md`
- **This summary:** `CURRENCY-REFACTOR-SUMMARY.md`
