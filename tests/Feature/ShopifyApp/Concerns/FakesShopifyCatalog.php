<?php

namespace Tests\Feature\ShopifyApp\Concerns;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Configures the bundle app for a test store and fakes Shopify's Admin GraphQL variant lookups.
 */
trait FakesShopifyCatalog
{
    protected const SHOP = 'client-store.myshopify.com';

    protected const SECRET = 'test-secret';

    protected function configureBundleApp(): void
    {
        config([
            'bundles.store_id' => null,
            'bundles.shop_domain' => self::SHOP,
            'bundles.client_id' => 'client-id',
            'bundles.client_secret' => self::SECRET,
            'bundles.access_token' => 'shpat_test',
            'bundles.map.enforce' => true,
            'bundles.map.require_all_skus' => false,
        ]);
    }

    protected function sessionHeaders(): array
    {
        $b64 = fn (string $v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $header = $b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $payload = $b64(json_encode([
            'aud' => 'client-id',
            'dest' => 'https://'.self::SHOP,
            'exp' => time() + 60,
            'nbf' => time() - 5,
        ]));
        $signature = $b64(hash_hmac('sha256', "{$header}.{$payload}", self::SECRET, true));

        return ['Authorization' => "Bearer {$header}.{$payload}.{$signature}"];
    }

    public static function variantId(int $n): string
    {
        return "gid://shopify/ProductVariant/{$n}";
    }

    /**
     * A variant node shaped like BundleCatalogService::fetchVariants asks for.
     *
     * `product` makes the variant belong to that product number (default: its own), `variant` sets the variant title,
     * `stock` makes it inventory-tracked with that quantity (default: untracked), `continue_selling` sets the policy.
     *
     * @param  array{sku?: ?string, price?: string, status?: string, channels?: ?array, title?: string, product?: int, variant?: string, stock?: int, continue_selling?: bool}  $overrides
     */
    protected function variantNode(int $n, array $overrides = []): array
    {
        $channels = array_key_exists('channels', $overrides) ? $overrides['channels'] : ['Online Store'];
        $product = $overrides['product'] ?? $n;

        return [
            'id' => self::variantId($n),
            'title' => $overrides['variant'] ?? 'Default Title',
            'sku' => array_key_exists('sku', $overrides) ? $overrides['sku'] : "SKU{$n}",
            'price' => $overrides['price'] ?? '20.00',
            'compareAtPrice' => null,
            'inventoryQuantity' => $overrides['stock'] ?? 50,
            'inventoryPolicy' => ($overrides['continue_selling'] ?? false) ? 'CONTINUE' : 'DENY',
            'availableForSale' => true,
            'inventoryItem' => ['tracked' => array_key_exists('stock', $overrides)],
            'image' => null,
            'product' => [
                'id' => "gid://shopify/Product/{$product}",
                'title' => $overrides['title'] ?? "Product {$product}",
                'handle' => "product-{$product}",
                'status' => $overrides['status'] ?? 'ACTIVE',
                'tags' => [],
                'resourcePublicationsV2' => ['nodes' => $channels === null ? [] : array_map(fn ($name) => ['publication' => ['name' => $name]], $channels)],
                'featuredMedia' => null,
            ],
        ];
    }

    /**
     * Fake the `nodes(ids:)` variant lookup: known ids return their node, others return null (deleted in Shopify).
     *
     * @param  array<int, array>  $nodes
     */
    protected function fakeCatalog(array $nodes): void
    {
        $byId = collect($nodes)->keyBy('id');

        Http::fake([
            '*/admin/api/*/graphql.json' => function (Request $request) use ($byId) {
                // variantsBySku: `sku:"A" OR sku:"B"`
                if (str_contains($request['query'] ?? '', 'productVariants')) {
                    preg_match_all('/sku:"((?:[^"\\\\]|\\\\.)*)"/', $request['variables']['q'] ?? '', $m);
                    $wanted = array_map('mb_strtolower', $m[1]);

                    return Http::response(['data' => ['productVariants' => ['nodes' => $byId
                        ->filter(fn ($n) => $n['sku'] !== null && in_array(mb_strtolower($n['sku']), $wanted, true))
                        ->map(fn ($n) => [
                            'id' => $n['id'],
                            'sku' => $n['sku'],
                            'title' => $n['title'],
                            'price' => $n['price'],
                            'product' => ['id' => $n['product']['id'], 'title' => $n['product']['title'], 'status' => $n['product']['status']],
                        ])->values()->all()]]]);
                }

                return Http::response(['data' => [
                    'nodes' => collect($request['variables']['ids'] ?? [])->map(fn ($id) => $byId->get($id))->all(),
                ]]);
            },
        ]);
    }

    /**
     * Funnel input as FunnelService::prepare receives it.
     *
     * @param  array<int, array>  $items
     */
    protected function funnelInput(array $items): array
    {
        return [
            'items' => $items,
            'trigger' => ['all' => true],
            'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
        ];
    }

    protected function offerItem(int $n, int $quantity = 2, string $type = 'percentage', float $value = 10): array
    {
        return [
            'variant_id' => self::variantId($n),
            'quantity' => $quantity,
            'discount_type' => $type,
            'discount_value' => $value,
        ];
    }
}
