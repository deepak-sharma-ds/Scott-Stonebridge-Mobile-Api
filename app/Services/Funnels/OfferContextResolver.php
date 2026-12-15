<?php

namespace App\Services\Funnels;

use App\Contracts\Shopify\StorefrontApiClientInterface;
use App\Services\Bundles\Gid;
use Illuminate\Support\Facades\Cache;

/**
 * Turns product ids into what the Storefront Feed matches on (id, tags, collection ids), for callers that only know a
 * product, like the mobile app. The storefront widget sends this itself; the mobile API cannot, so the backend reads it
 * from Shopify, cached a few minutes per product.
 */
class OfferContextResolver
{
    public function __construct(protected StorefrontApiClientInterface $storefront) {}

    /**
     * @param  array<int, string|int>  $productIds  Shopify product GIDs or numeric ids
     * @return array<int, array{id: int, tags: array<int, string>, collections: array<int, int>}> keyed by numeric product id; a product Shopify does not return is left out
     */
    public function resolve(array $productIds): array
    {
        $ids = collect($productIds)->map(fn ($id) => self::numericId($id))->filter()->unique()->values();

        $found = [];
        $missing = [];
        foreach ($ids as $id) {
            $cached = Cache::get($this->key($id));
            if (is_array($cached)) {
                $found[$id] = $cached;
            } else {
                $missing[] = $id;
            }
        }

        foreach (array_chunk($missing, 50) as $chunk) {
            $response = $this->storefront->query('storefront/products/get_bundle_offer_context', [
                'ids' => array_map(fn (int $id) => Gid::make('Product', $id), $chunk),
            ]);

            foreach ((array) ($response['data']['nodes'] ?? []) as $node) {
                if (! is_array($node) || empty($node['id'])) {
                    continue;
                }
                $context = [
                    'id' => self::numericId($node['id']),
                    'tags' => array_values(array_map('strval', (array) ($node['tags'] ?? []))),
                    'collections' => array_values(array_map(
                        fn ($edge) => self::numericId($edge['node']['id'] ?? ''),
                        (array) ($node['collections']['edges'] ?? [])
                    )),
                ];
                Cache::put($this->key($context['id']), $context, (int) config('bundles.feed.context_cache_seconds', 300));
                $found[$context['id']] = $context;
            }
        }

        return $found;
    }

    /**
     * The number of a Shopify id, given as a GID (gid://shopify/Product/123) or already numeric; 0 when there is none.
     */
    public static function numericId(string|int $id): int
    {
        return preg_match('/(\d+)\s*$/', (string) $id, $m) ? (int) $m[1] : 0;
    }

    protected function key(int $id): string
    {
        return 'funnels.offer-context.'.$id;
    }
}
