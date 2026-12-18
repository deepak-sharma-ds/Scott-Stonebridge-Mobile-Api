<?php

namespace App\Services\Funnels;

use App\Contracts\Shopify\StorefrontApiClientInterface;
use App\Models\Funnels\FunnelFeedEntry;
use App\Services\Bundles\Gid;
use App\Services\CurrencyCountryMapService;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * The exact price of a bundle in the buyer's currency: Shopify prices it itself. The lines are put in a throwaway
 * Storefront cart in the buyer's market, tagged for the funnel like a real accepted offer, so Shopify's own discount
 * Function runs on them. Its answer is the price the shopper will be charged, with no rate worked out here.
 * The cart is never used again (Shopify drops unused carts) and is not the shopper's cart.
 */
class BundleQuoteService
{
    /** The line attribute that names the funnel a line was added for (read by the discount and the order webhook). */
    public const FUNNEL_ATTRIBUTE = '_zb_funnel';

    public const PLACEMENT_ATTRIBUTE = '_zb_placement';

    public function __construct(protected StorefrontApiClientInterface $storefront, protected FeedPublisher $feed) {}

    /**
     * The variant ids a funnel offers (flat items and the variants of its offer products).
     *
     * @return array<int, int>
     */
    public function offeredVariantIds(FunnelFeedEntry $entry): array
    {
        $payload = (array) $entry->payload;
        $ids = array_column((array) ($payload['items'] ?? []), 'variant_id');
        foreach ((array) ($payload['offer_products'] ?? []) as $product) {
            $ids = array_merge($ids, array_column((array) ($product['variants'] ?? []), 'variant_id'));
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * @param  array<int, array{variant_id: int, quantity: int}>  $lines
     * @return array<string, mixed>
     *
     * @throws QuoteRefusedException when Shopify refuses the cart (a variant that cannot be bought, for example)
     * @throws RuntimeException when Shopify cannot be reached or answers something unusable
     */
    public function quote(int $funnelId, array $lines, string $currency): array
    {
        $currency = strtoupper(trim($currency));
        $country = CurrencyCountryMapService::getCountryCode($currency);

        $key = $this->cacheKey($funnelId, $lines, $country);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $quote = $this->fromShopify($funnelId, $lines, $country);
        Cache::put($key, $quote, (int) config('bundles.feed.quote_cache_seconds', 60));

        return $quote;
    }

    /**
     * @param  array<int, array{variant_id: int, quantity: int}>  $lines
     * @return array<string, mixed>
     */
    protected function fromShopify(int $funnelId, array $lines, string $country): array
    {
        $input = ['lines' => array_map(fn (array $line) => [
            'merchandiseId' => Gid::make('ProductVariant', $line['variant_id']),
            'quantity' => $line['quantity'],
            'attributes' => [
                ['key' => self::FUNNEL_ATTRIBUTE, 'value' => (string) $funnelId],
                ['key' => self::PLACEMENT_ATTRIBUTE, 'value' => 'mobile'],
            ],
        ], $lines)];

        $response = $this->storefront->query('storefront/cart/preview_cart', ['input' => $input, 'country' => $country]);
        $created = $response['data']['cartCreate'] ?? null;

        if (! empty($created['userErrors'])) {
            throw new QuoteRefusedException(implode(' ', array_map(fn ($e) => (string) ($e['message'] ?? 'The cart was refused.'), $created['userErrors'])));
        }

        $cart = $created['cart'] ?? null;
        if (! is_array($cart) || ! isset($cart['cost']['totalAmount']['amount'], $cart['cost']['subtotalAmount']['amount'])) {
            throw new RuntimeException('Shopify returned no cart for the bundle quote.');
        }

        $quoted = [];
        $discount = 0.0;
        foreach ((array) ($cart['lines']['edges'] ?? []) as $edge) {
            $node = (array) ($edge['node'] ?? []);
            $allocations = array_map(fn ($a) => [
                'title' => $a['title'] ?? null,
                'amount' => (string) ($a['discountedAmount']['amount'] ?? '0'),
            ], (array) ($node['discountAllocations'] ?? []));
            $lineDiscount = array_sum(array_map(fn ($a) => (float) $a['amount'], $allocations));
            $discount += $lineDiscount;

            $quoted[] = [
                'variant_id' => OfferContextResolver::numericId((string) ($node['merchandise']['id'] ?? '')),
                'quantity' => (int) ($node['quantity'] ?? 0),
                'unit' => (string) ($node['cost']['amountPerQuantity']['amount'] ?? '0'),
                'subtotal' => (string) ($node['cost']['subtotalAmount']['amount'] ?? '0'),
                'discount' => number_format($lineDiscount, 2, '.', ''),
                'total' => (string) ($node['cost']['totalAmount']['amount'] ?? '0'),
                'discount_allocations' => $allocations,
            ];
        }

        return [
            'funnel_id' => $funnelId,
            'currency' => (string) $cart['cost']['totalAmount']['currencyCode'],
            'lines' => $quoted,
            'subtotal' => (string) $cart['cost']['subtotalAmount']['amount'],
            'discount' => number_format($discount, 2, '.', ''),
            'total' => (string) $cart['cost']['totalAmount']['amount'],
            'discount_applied' => $discount > 0,
        ];
    }

    /**
     * Keyed by the feed version too, so a funnel change is never answered from an older quote.
     *
     * @param  array<int, array{variant_id: int, quantity: int}>  $lines
     */
    protected function cacheKey(int $funnelId, array $lines, string $country): string
    {
        usort($lines, fn ($a, $b) => $a['variant_id'] <=> $b['variant_id']);

        return 'funnels.quote.'.md5(json_encode([$funnelId, $country, $this->feed->version(), $lines]));
    }
}
