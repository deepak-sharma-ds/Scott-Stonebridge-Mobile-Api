# Currency Mapping: Before vs After

## Before: Hardcoded Static Mapping

### Code (Duplicated in 3 services)
```php
protected function getCurrencyCountryCode(): string
{
    $currency = request()->get('currency', 'GBP');
    
    $currencyToCountry = [
        'GBP' => 'GB',
        'USD' => 'US',
        'EUR' => 'DE',
        'CAD' => 'CA',
        'AUD' => 'AU',
        'JPY' => 'JP',
        'CHF' => 'CH',
        'NZD' => 'NZ',
        'SEK' => 'SE',
        'DKK' => 'DK',
        'NOK' => 'NO',
    ];
    
    return $currencyToCountry[$currency] ?? 'GB';
}
```

### Issues
- ❌ Only 11 currencies supported
- ❌ Hardcoded in 3 different services
- ❌ Doesn't reflect actual Shopify markets
- ❌ Requires code changes to add currencies
- ❌ No caching
- ❌ Inconsistent with markets API

## After: Dynamic Market-Based Mapping

### Code (Centralized)
```php
// In BaseService
protected function getCurrencyCountryCode(): string
{
    $currency = request()->get('currency', config('shopify.currency', 'GBP'));
    return \App\Services\CurrencyCountryMapService::getCountryCode($currency);
}

// In CurrencyCountryMapService
public static function getCountryCode(string $currencyCode): string
{
    // Try dynamic mapping from Shopify markets (cached 24h)
    $countryCode = static::getCountryCodeFromMarkets($currencyCode);
    
    if ($countryCode) {
        return $countryCode;
    }
    
    // Fallback to expanded static mapping (30+ currencies)
    return static::$fallbackMapping[$currencyCode] ?? 'GB';
}
```

### Benefits
- ✅ All Shopify markets automatically supported
- ✅ Centralized in one service
- ✅ Reflects actual store configuration
- ✅ No code changes for new markets
- ✅ 24-hour caching for performance
- ✅ Expanded fallback (30+ currencies)
- ✅ Consistent with markets API

## Comparison Table

| Feature | Before | After |
|---------|--------|-------|
| Supported Currencies | 11 hardcoded | All markets + 30+ fallback |
| Data Source | Static array | Shopify Markets API |
| Caching | None | 24 hours |
| Code Duplication | 3 services | 1 centralized service |
| Maintenance | Manual code updates | Automatic from Shopify |
| Performance | Fast (static) | Fast (cached) |
| Accuracy | May be outdated | Always current |
| Flexibility | Low | High |

## Example: Adding a New Currency

### Before
```php
// Step 1: Update BaseService.php
$currencyToCountry = [
    // ... existing
    'INR' => 'IN', // Add manually
];

// Step 2: Update HomeService.php
$currencyMap = [
    // ... existing
    'INR' => 'IN', // Add manually
];

// Step 3: Update WishlistService.php
$currencyMap = [
    // ... existing
    'INR' => 'IN', // Add manually
];

// Step 4: Deploy code changes
```

### After
```
Step 1: Add market in Shopify admin
Step 2: Done! ✅

(API automatically picks it up within 24 hours or on cache clear)
```

## Real-World Scenario

### Scenario: Store expands to India

**Before:**
1. Add India market in Shopify ✅
2. Update code in 3 files ❌
3. Test changes ❌
4. Deploy to production ❌
5. Wait for deployment ❌

**After:**
1. Add India market in Shopify ✅
2. Done! (or clear cache for immediate effect)

## Frontend Experience

### Before
```bash
# Only 11 currencies work properly
curl -H 'X-Currency: INR' /api/v1/products
# Falls back to GBP (wrong!)
```

### After
```bash
# All configured markets work
curl -H 'X-Currency: INR' /api/v1/products
# Returns INR prices correctly ✅
```
