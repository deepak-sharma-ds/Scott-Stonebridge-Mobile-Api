<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Bundles\BundleSyncLog;
use App\Models\Funnels\Funnel;
use App\Services\Funnels\FunnelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * Offer Products in the storefront config (v2) and in the Discount Function's config (ADR 0031, ticket 04).
 */
class FunnelOfferProductSyncTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        config(['bundles.discount_mode' => 'function']);

        Http::fake(['*/admin/api/*/graphql.json' => function (Request $request) {
            $query = $request['query'] ?? '';

            return Http::response(['data' => match (true) {
                str_contains($query, 'currentAppInstallation') => ['currentAppInstallation' => ['id' => 'gid://shopify/AppInstallation/1']],
                str_contains($query, 'currencyCode') => ['shop' => ['currencyCode' => 'GBP']],
                str_contains($query, 'metafieldsSet') => ['metafieldsSet' => ['metafields' => [['id' => 'gid://shopify/Metafield/1']], 'userErrors' => []]],
                str_contains($query, 'discountAutomaticAppCreate') => ['discountAutomaticAppCreate' => ['automaticAppDiscount' => ['discountId' => 'gid://shopify/DiscountAutomaticApp/9'], 'userErrors' => []]],
                default => ['discountAutomaticDelete' => ['deletedAutomaticDiscountId' => 'x', 'userErrors' => []]],
            }]);
        }]);
    }

    /**
     * Items as [product, variant, variant title, quantity, discount type, discount value, is default].
     *
     * @param  array<int, array{0: int, 1: int, 2: ?string, 3: int, 4: string, 5: float, 6?: bool}>  $specs
     */
    protected function makeFunnel(string $mode, array $specs = [], string $status = Funnel::ACTIVE): Funnel
    {
        $funnel = Funnel::create([
            'shop_domain' => self::SHOP, 'name' => "Funnel {$mode}", 'status' => $status,
            'trigger' => ['all' => true], 'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['variant_selection' => $mode], 'design' => [], 'translations' => [],
        ]);

        $specs = $specs ?: [
            [1, 11, 'S', 2, 'percentage', 10],
            [1, 12, 'M', 3, 'percentage', 20, true],
            [2, 21, null, 1, 'percentage', 10],
        ];
        foreach ($specs as $position => $spec) {
            [$product, $variant, $variantTitle, $quantity, $type, $value] = $spec;
            $default = $spec[6] ?? false;

            $funnel->items()->create([
                'product_id' => "gid://shopify/Product/{$product}", 'variant_id' => self::variantId($variant),
                'product_title' => "Product {$product}", 'variant_title' => $variantTitle ?? 'Default Title',
                'handle' => "product-{$product}", 'image_url' => null, 'price' => 10, 'quantity' => $quantity,
                'discount_type' => $type, 'discount_value' => $value, 'position' => $position,
                'is_default' => $default,
            ]);
        }

        return $funnel->load('items');
    }

    protected function sync(Funnel $funnel): void
    {
        app(FunnelSyncService::class)->sync($funnel);
    }

    /**
     * @return array<string, mixed>
     */
    protected function publishedConfig(): array
    {
        $requests = Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsSet'));
        $this->assertNotEmpty($requests, 'No storefront config was published.');

        return json_decode($requests->last()[0]['variables']['metafields'][0]['value'], true);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function functionConfig(): ?array
    {
        $requests = Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'discountAutomaticAppCreate'));

        return $requests->isEmpty() ? null : json_decode($requests->last()[0]['variables']['discount']['metafields'][0]['value'], true);
    }

    public function test_the_storefront_config_is_version_two_with_offer_products_in_dropdown_mode(): void
    {
        $this->sync($this->makeFunnel('dropdown'));

        $config = $this->publishedConfig();
        $funnel = $config['funnels'][0];

        $this->assertSame(2, $config['v']);
        $this->assertSame('dropdown', $funnel['settings']['variant_selection']);
        $this->assertCount(3, $funnel['items']);
        $this->assertCount(2, $funnel['offer_products']);

        $first = $funnel['offer_products'][0];
        $this->assertSame(1, $first['product_id']);
        $this->assertSame('product-1', $first['handle']);
        $this->assertSame('Product 1', $first['title']);
        $this->assertSame(12, $first['default_variant_id']);
        $this->assertSame([11, 12], array_column($first['variants'], 'variant_id'));
        $this->assertSame(['S', 'M'], array_column($first['variants'], 'variant'));
        $this->assertSame([2, 3], array_column($first['variants'], 'qty'));
        $this->assertEquals([10, 20], array_column($first['variants'], 'value'));
        $this->assertSame('percentage', $first['variants'][0]['type']);
        $this->assertArrayHasKey('max', $first['variants'][0]);
        $this->assertArrayHasKey('image', $first['variants'][0]);

        $second = $funnel['offer_products'][1];
        $this->assertSame(21, $second['default_variant_id']);
        $this->assertNull($second['variants'][0]['variant']);
    }

    public function test_separate_mode_publishes_one_single_variant_offer_product_per_variant(): void
    {
        $this->sync($this->makeFunnel('separate'));

        $funnel = $this->publishedConfig()['funnels'][0];

        $this->assertSame('separate', $funnel['settings']['variant_selection']);
        $this->assertCount(3, $funnel['offer_products']);
        $this->assertSame([[11], [12], [21]], array_map(fn ($p) => array_column($p['variants'], 'variant_id'), $funnel['offer_products']));
        $this->assertSame([11, 12, 21], array_column($funnel['offer_products'], 'default_variant_id'));
    }

    public function test_the_flat_items_keep_exactly_their_old_shape(): void
    {
        $this->sync($this->makeFunnel('separate'));

        $items = $this->publishedConfig()['funnels'][0]['items'];

        $this->assertCount(3, $items);
        $this->assertEquals([
            'product_id' => 1, 'variant_id' => 11, 'handle' => 'product-1', 'title' => 'Product 1', 'variant' => 'S',
            'image' => null, 'qty' => 2, 'max' => null, 'type' => 'percentage', 'value' => 10,
        ], $items[0]);
        $this->assertNull($items[2]['variant']);
    }

    public function test_the_function_config_carries_the_mode_and_offer_products(): void
    {
        $this->sync($this->makeFunnel('dropdown'));

        $config = $this->functionConfig();

        $this->assertSame('dropdown', $config['mode']);
        $this->assertFalse($config['single']);
        $this->assertCount(3, $config['items']);
        $this->assertCount(2, $config['offer_products']);

        $first = $config['offer_products'][0];
        $this->assertSame('gid://shopify/Product/1', $first['product_id']);
        $this->assertSame([self::variantId(11), self::variantId(12)], array_column($first['variants'], 'variant_id'));
        $this->assertSame([2, 3], array_column($first['variants'], 'qty'));
        $this->assertSame(['percentage', 'percentage'], array_column($first['variants'], 'type'));
        $this->assertEquals([10, 20], array_column($first['variants'], 'value'));
        $this->assertSame(['BUNDLE OFFER 10% OFF', 'BUNDLE OFFER 20% OFF'], array_column($first['variants'], 'message'));
    }

    public function test_the_function_config_in_separate_mode_has_single_variant_products_and_the_old_items(): void
    {
        $this->sync($this->makeFunnel('separate'));

        $config = $this->functionConfig();

        $this->assertSame('separate', $config['mode']);
        $this->assertCount(3, $config['offer_products']);
        $this->assertSame([self::variantId(11), self::variantId(12), self::variantId(21)], array_column($config['items'], 'variant_id'));
        $this->assertEquals([
            'variant_id' => self::variantId(11), 'qty' => 2, 'type' => 'percentage', 'value' => 10, 'message' => 'BUNDLE OFFER 10% OFF',
        ], $config['items'][0]);
    }

    public function test_a_variant_without_a_discount_has_no_message(): void
    {
        $this->sync($this->makeFunnel('dropdown', [
            [1, 11, 'S', 1, 'none', 0],
            [1, 12, 'M', 1, 'percentage', 10, true],
            [2, 21, null, 1, 'percentage', 10],
        ]));

        $variants = $this->functionConfig()['offer_products'][0]['variants'];

        $this->assertNull($variants[0]['message']);
        $this->assertSame('BUNDLE OFFER 10% OFF', $variants[1]['message']);
    }

    public function test_a_funnel_with_no_discount_creates_no_function_discount_but_still_publishes_offer_products(): void
    {
        $this->sync($this->makeFunnel('dropdown', [
            [1, 11, 'S', 1, 'none', 0],
            [1, 12, 'M', 1, 'none', 0],
            [2, 21, null, 1, 'none', 0],
        ]));

        $this->assertNull($this->functionConfig());
        $this->assertCount(2, $this->publishedConfig()['funnels'][0]['offer_products']);
    }

    public function test_only_active_funnels_are_published(): void
    {
        $this->sync($this->makeFunnel('dropdown', [], Funnel::INACTIVE));

        $this->assertSame([], $this->publishedConfig()['funnels']);
        $this->assertNull($this->functionConfig());
    }

    public function test_the_sync_log_mentions_the_offer_products(): void
    {
        $funnel = $this->makeFunnel('dropdown');

        $this->sync($funnel);

        $steps = BundleSyncLog::where('funnel_id', $funnel->id)->latest('id')->firstOrFail()->details['steps'];
        $this->assertTrue(collect($steps)->contains(fn ($s) => str_contains($s, 'complete bundle of 2 product(s)')), json_encode($steps));
        $this->assertTrue(collect($steps)->contains(fn ($s) => str_contains($s, '1 active funnel(s), 2 offer product(s)')), json_encode($steps));
    }
}
