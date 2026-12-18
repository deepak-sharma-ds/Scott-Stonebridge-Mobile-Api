<?php

namespace App\Services\Funnels;

use App\Contracts\Shopify\StorefrontApiClientInterface;
use App\Services\Bundles\Gid;
use App\Services\CurrencyCountryMapService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The rate that turns the feed's shop-currency numbers (a fixed discount, the cart value condition) into the buyer's
 * currency, as the storefront widget does with `Shopify.currency.rate`. The Storefront API does not expose the rate, so it is
 * read from how Shopify itself prices one of the offered variants in the shop's market and in the buyer's market.
 * Cached for an hour per currency pair. The cart's own amounts (cost, discount allocations) come from Shopify and
 * stay the authority on what the shopper pays; this is for showing an offer before it is added.
 */
class BuyerCurrencyResolver
{
    /** How many offered variants are priced to find the rate (the dearest is used, so rounding matters least). */
    protected const SAMPLE_VARIANTS = 10;

    public function __construct(protected StorefrontApiClientInterface $storefront) {}

    /**
     * @param  array<int, int|string>  $variantIds  numeric ids of the variants the answer offers
     * @return array{currency: string, rate: float|null} the currency the buyer is shown, and shop currency to it; null when it could not be worked out
     */
    public function resolve(string $shopCurrency, string $buyerCurrency, array $variantIds): array
    {
        $shop = strtoupper(trim($shopCurrency));
        $buyer = strtoupper(trim($buyerCurrency));

        if ($shop === $buyer) {
            return ['currency' => $buyer, 'rate' => 1.0];
        }

        $key = 'funnels.buyer-rate.'.$shop.'.'.$buyer;
        $cached = Cache::get($key);
        if (is_array($cached) && isset($cached['currency'], $cached['rate'])) {
            return ['currency' => (string) $cached['currency'], 'rate' => (float) $cached['rate']];
        }

        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $variantIds)))), 0, self::SAMPLE_VARIANTS);
        if ($ids === []) {
            return ['currency' => $buyer, 'rate' => null];
        }

        try {
            $found = $this->fromPrices($shop, $buyer, $ids);
        } catch (Throwable $e) {
            Log::warning('Buyer currency rate: could not read the variant prices.', ['shop' => $shop, 'buyer' => $buyer, 'error' => $e->getMessage()]);

            return ['currency' => $buyer, 'rate' => null];
        }

        if ($found === null) {
            return ['currency' => $buyer, 'rate' => null];
        }

        Cache::put($key, $found, (int) config('bundles.feed.rate_cache_seconds', 3600));

        return $found;
    }

    /**
     * @param  array<int, int>  $ids
     * @return array{currency: string, rate: float}|null
     */
    protected function fromPrices(string $shop, string $buyer, array $ids): ?array
    {
        $gids = array_map(fn (int $id) => Gid::make('ProductVariant', $id), $ids);
        $inShop = $this->prices($gids, $shop);
        $inBuyer = $this->prices($gids, $buyer);

        // The dearest variant priced in both markets.
        $best = null;
        foreach ($inShop as $id => $price) {
            if (! isset($inBuyer[$id]) || $price['amount'] <= 0 || $inBuyer[$id]['amount'] <= 0) {
                continue;
            }
            if ($best === null || $price['amount'] > $inShop[$best]['amount']) {
                $best = $id;
            }
        }

        if ($best === null) {
            return null;
        }

        // A buyer market Shopify does not serve is shown in the shop currency: nothing to convert.
        $shown = $inBuyer[$best]['currency'];
        if ($shown === $inShop[$best]['currency']) {
            return ['currency' => $shown, 'rate' => 1.0];
        }

        return ['currency' => $shown, 'rate' => round($inBuyer[$best]['amount'] / $inShop[$best]['amount'], 6)];
    }

    /**
     * @param  array<int, string>  $gids
     * @return array<int, array{amount: float, currency: string}> keyed by numeric variant id
     */
    protected function prices(array $gids, string $currency): array
    {
        $response = $this->storefront->query('storefront/products/get_variant_prices', [
            'ids' => $gids,
            'country' => CurrencyCountryMapService::getCountryCode($currency),
        ]);

        $prices = [];
        foreach ((array) ($response['data']['nodes'] ?? []) as $node) {
            if (! is_array($node) || empty($node['id']) || ! isset($node['price']['amount'], $node['price']['currencyCode'])) {
                continue;
            }
            $prices[OfferContextResolver::numericId($node['id'])] = ['amount' => (float) $node['price']['amount'], 'currency' => strtoupper((string) $node['price']['currencyCode'])];
        }

        return $prices;
    }
}
