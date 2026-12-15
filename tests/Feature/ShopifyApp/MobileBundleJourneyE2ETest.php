<?php

namespace Tests\Feature\ShopifyApp;

use App\Contracts\Shopify\StorefrontApiClientInterface;
use App\Models\Funnels\Funnel;
use App\Models\Funnels\FunnelFeedEntry;
use App\Models\Funnels\FunnelOrder;
use App\Models\Funnels\FunnelStat;
use App\Services\Funnels\FunnelTrackingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\Mocks\MockShopifyClient;
use Tests\TestCase;

/**
 * QA style journeys for the mobile app: the admin saves funnels through the real admin API (sync, rules, feed), a
 * shopper uses POST /api/v1/bundle-offers on a product page and the cart, accepts an offer, sends events and orders.
 * Shopify (Admin and Storefront) is faked. The website's proxy endpoint is the reference the mobile answer must agree with.
 */
class MobileBundleJourneyE2ETest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected int $nextDiscount = 100;

    /** @var array<int, int|null> variant id => stock (null = untracked); a variant not listed has 40 tracked. */
    protected array $stockOf = [];

    /** When set, the Admin API refuses the variant (stock) lookup. */
    protected bool $stockLookupFails = false;

    protected MockShopifyClient $storefront;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        config([
            'bundles.discount_mode' => 'shared',
            'bundles.funnel.rule_sync_connection' => 'sync',
            'bundles.funnel.rule_sync_lock_wait' => 1,
            'bundles.discount_function_handle' => 'bundle-discount',
        ]);
        Cache::flush();
        RateLimiter::clear('offers:127.0.0.1');
        RateLimiter::clear('feed:127.0.0.1');

        $this->storefront = new MockShopifyClient;
        $this->app->instance(StorefrontApiClientInterface::class, $this->storefront);

        Http::fake(['*/admin/api/*/graphql.json' => function (Request $request) {
            $query = $request['query'] ?? '';

            return Http::response(['data' => match (true) {
                str_contains($query, 'nodes(ids') && $this->stockLookupFails => throw new \RuntimeException('Admin API down'),
                str_contains($query, 'nodes(ids') => ['nodes' => collect($request['variables']['ids'] ?? [])->map(function ($gid) {
                    $n = (int) basename($gid);
                    $stock = array_key_exists($n, $this->stockOf) ? $this->stockOf[$n] : 40;

                    return $stock === null ? $this->variantNode($n) : $this->variantNode($n, ['stock' => $stock]);
                })->all()],
                str_contains($query, 'discountNodesCount') => ['discountNodesCount' => ['count' => 0]],
                str_contains($query, 'discountNode(') => ['discountNode' => ['id' => 'x', 'discount' => ['status' => 'ACTIVE']]],
                str_contains($query, 'discountAutomaticActivate') => ['discountAutomaticActivate' => ['automaticDiscountNode' => ['id' => 'x'], 'userErrors' => []]],
                str_contains($query, 'discountAutomaticAppCreate') => ['discountAutomaticAppCreate' => ['automaticAppDiscount' => ['discountId' => 'gid://shopify/DiscountAutomaticApp/'.$this->nextDiscount++], 'userErrors' => []]],
                str_contains($query, 'currentAppInstallation') => ['currentAppInstallation' => ['id' => 'gid://shopify/AppInstallation/1']],
                str_contains($query, 'currencyCode') => ['shop' => ['currencyCode' => 'GBP']],
                str_contains($query, 'metafieldsSet') => ['metafieldsSet' => ['metafields' => [['id' => 'gid://shopify/Metafield/1']], 'userErrors' => []]],
                str_contains($query, 'metafieldsDelete') => ['metafieldsDelete' => ['deletedMetafields' => [], 'userErrors' => []]],
                default => ['shopifyFunctions' => ['nodes' => [['title' => 'Scott bundle discount', 'apiType' => 'discount']]]],
            }]);
        }]);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param  array<string, mixed>  $body
     */
    protected function admin(string $method, string $uri, array $body = []): TestResponse
    {
        return $this->json($method, "/api/shopify-app{$uri}", $body, $this->sessionHeaders());
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function saveFunnel(array $overrides = [], int $first = 11, int $second = 21): TestResponse
    {
        $body = array_replace_recursive([
            'name' => 'Bundle', 'status' => 'active', 'trigger' => ['all' => true],
            'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage'], 'cart_page' => ['enabled' => true]],
            'settings' => ['variant_selection' => 'separate'],
            'items' => [
                ['variant_id' => self::variantId($first), 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10],
                ['variant_id' => self::variantId($second), 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10],
            ],
        ], $overrides);

        return $this->admin('POST', '/funnels', $body);
    }

    /**
     * @param  array<int, string>  $tags
     * @param  array<int, int>  $collections
     * @return array<string, mixed>
     */
    protected function productNode(int $id, array $tags = [], array $collections = []): array
    {
        return ['id' => "gid://shopify/Product/{$id}", 'tags' => $tags, 'collections' => ['edges' => array_map(fn ($c) => ['node' => ['id' => "gid://shopify/Collection/{$c}"]], $collections)]];
    }

    /**
     * @param  array<int, array<string, mixed>|null>  $nodes
     */
    protected function mockProducts(array $nodes): void
    {
        $this->storefront->mockResponse('storefront/products/get_bundle_offer_context', ['data' => ['nodes' => $nodes]]);
    }

    /**
     * @param  array<int, array{product: int, qty?: int, attributes?: array<int, array{key: string, value: string}>}>  $lines
     */
    protected function mockCart(array $lines): void
    {
        $this->storefront->mockResponse('storefront/cart/get_cart', ['data' => ['cart' => [
            'id' => 'gid://shopify/Cart/abc?key=k', 'checkoutUrl' => 'https://shop.test/cart/c/abc?key=k',
            'lines' => ['edges' => array_map(fn ($line, $i) => ['node' => [
                'id' => "gid://shopify/CartLine/{$i}", 'quantity' => $line['qty'] ?? 1, 'attributes' => $line['attributes'] ?? [],
                'merchandise' => ['id' => 'gid://shopify/ProductVariant/'.($line['product'] * 10), 'title' => 'V', 'product' => ['id' => "gid://shopify/Product/{$line['product']}", 'title' => 'P', 'handle' => 'p']],
            ]], $lines, array_keys($lines))],
            'cost' => ['subtotalAmount' => ['amount' => '10.00', 'currencyCode' => 'GBP'], 'totalAmount' => ['amount' => '10.00', 'currencyCode' => 'GBP']],
        ]]]);
    }

    /**
     * @return array<int, int>
     */
    protected function mobileProduct(int $id, array $tags = [], array $collections = []): array
    {
        Cache::forget('funnels.offer-context.'.$id);
        $this->mockProducts([$this->productNode($id, $tags, $collections)]);

        return $this->ids($this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => "gid://shopify/Product/{$id}"]));
    }

    /**
     * @param  array<int, array{id: int, tags?: array<int, string>, collections?: array<int, int>}>  $items
     * @return array<int, int>
     */
    protected function mobileCart(array $items): array
    {
        $this->mockCart(array_map(fn ($i) => ['product' => $i['id']], $items));
        $this->mockProducts(array_map(fn ($i) => $this->productNode($i['id'], $i['tags'] ?? [], $i['collections'] ?? []), $items));
        foreach ($items as $i) {
            Cache::forget('funnels.offer-context.'.$i['id']);
        }

        return $this->ids($this->postJson('/api/v1/bundle-offers', ['type' => 'cart', 'cart_id' => 'gid://shopify/Cart/abc?key=k']));
    }

    /**
     * @return array<int, int>
     */
    protected function ids(TestResponse $response): array
    {
        return array_column($response->assertOk()->json('data.funnels'), 'id');
    }

    /**
     * The website's answer for the same page, through the signed proxy.
     *
     * @param  array<string, mixed>  $context
     * @return array<int, int>
     */
    protected function websiteIds(array $context): array
    {
        $query = ['shop' => self::SHOP, 'timestamp' => (string) time()];
        $query['signature'] = hash_hmac('sha256', 'shop='.self::SHOP.'timestamp='.$query['timestamp'], self::SECRET);

        return array_column($this->postJson('/api/bundle-app/proxy/funnels?'.http_build_query($query), $context)->assertOk()->json('funnels'), 'id');
    }

    // ---------------------------------------------------------------- matrix: every trigger x placement x page

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function triggers(): array
    {
        return [
            'all' => [['all' => true]],
            'page product' => [['all' => false, 'products' => [['id' => 'gid://shopify/Product/100']]]],
            'other product' => [['all' => false, 'products' => [['id' => 'gid://shopify/Product/999']]]],
            'page collection' => [['all' => false, 'collections' => [['id' => 'gid://shopify/Collection/7']]]],
            'other collection' => [['all' => false, 'collections' => [['id' => 'gid://shopify/Collection/8']]]],
            'page tag other case' => [['all' => false, 'tags' => ['crystal']]],
            'other tag' => [['all' => false, 'tags' => ['nope']]],
            'cart value only' => [['all' => false, 'cart_value' => ['enabled' => true, 'min' => 50]]],
            'page product plus cart value' => [['all' => false, 'products' => [['id' => 'gid://shopify/Product/100']], 'cart_value' => ['enabled' => true, 'min' => 50]]],
            'mixed, one matches' => [['all' => false, 'products' => [['id' => 'gid://shopify/Product/999']], 'tags' => ['CRYSTAL', 'x']]],
            'mixed, none match' => [['all' => false, 'products' => [['id' => 'gid://shopify/Product/999']], 'collections' => [['id' => 'gid://shopify/Collection/8']], 'tags' => ['x']]],
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function placements(): array
    {
        return [
            'product inpage' => [['product_page' => ['enabled' => true, 'style' => 'inpage'], 'cart_page' => ['enabled' => false]]],
            'product popup' => [['product_page' => ['enabled' => true, 'style' => 'popup'], 'cart_page' => ['enabled' => false]]],
            'cart only' => [['product_page' => ['enabled' => false], 'cart_page' => ['enabled' => true]]],
            'both' => [['product_page' => ['enabled' => true, 'style' => 'inpage'], 'cart_page' => ['enabled' => true]]],
        ];
    }

    public function test_the_mobile_answer_agrees_with_the_website_for_every_trigger_placement_and_page(): void
    {
        $funnels = [];
        $n = 0;
        foreach (self::triggers() as $triggerName => [$trigger]) {
            foreach (self::placements() as $placementName => [$placements]) {
                $id = $this->saveFunnel(['name' => "{$triggerName} / {$placementName}", 'trigger' => $trigger, 'placements' => $placements], 3000 + $n * 2, 3001 + $n * 2)->assertOk()->json('data.id');
                $funnels[$id] = [$triggerName, $placementName];
                $n++;
            }
        }
        $this->assertCount(44, $funnels);

        $item = fn (int $id, array $tags = [], array $collections = []) => ['id' => $id, 'tags' => $tags, 'collections' => $collections];
        $pages = [
            'product matching all kinds' => ['product', $item(100, ['Crystal'], [7])],
            'product matching nothing' => ['product', $item(555)],
            'product tag only' => ['product', $item(556, ['CRYSTAL'])],
            'product collection only' => ['product', $item(557, [], [7])],
            'cart with the page product' => ['cart', [$item(100, ['Crystal'], [7])]],
            'cart with something else' => ['cart', [$item(555)]],
            'cart of two, second matches' => ['cart', [$item(555), $item(100, ['Crystal'], [7])]],
            'empty cart' => ['cart', []],
        ];

        $compared = 0;
        foreach ($pages as $label => [$type, $payload]) {
            if ($type === 'product') {
                $mobile = $this->mobileProduct($payload['id'], $payload['tags'], $payload['collections']);
                $website = $this->websiteIds(['type' => 'product', 'product' => $payload]);
            } else {
                $mobile = $payload === [] ? $this->mobileEmptyCart() : $this->mobileCart($payload);
                $website = $this->websiteIds(['type' => 'cart', 'cart' => ['total' => 1000, 'items' => $payload]]);
            }

            $this->assertSame($website, $mobile, "{$label}: mobile and website disagree");
            $compared++;
        }
        $this->assertSame(8, $compared);

        // Spot checks that the answers are not both wrongly empty.
        $this->assertNotSame([], $this->mobileProduct(100, ['Crystal'], [7]));
        $this->assertNotContains(array_search(['other product', 'product inpage'], $funnels, true), $this->mobileProduct(555));
    }

    /**
     * @return array<int, int>
     */
    protected function mobileEmptyCart(): array
    {
        $this->mockCart([]);
        $this->mockProducts([]);

        return $this->ids($this->postJson('/api/v1/bundle-offers', ['type' => 'cart', 'cart_id' => 'gid://shopify/Cart/abc']));
    }

    // ---------------------------------------------------------------- journey: the shopper's whole path

    public function test_the_shoppers_whole_journey_from_product_page_to_an_attributed_order(): void
    {
        $id = $this->saveFunnel(['name' => 'Gift set', 'trigger' => ['all' => false, 'tags' => ['gift']]])->assertOk()->json('data.id');

        // 1. Product page: the offer, with items, stock and the shop currency.
        $page = $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100']);
        $this->mockProducts([$this->productNode(100, ['Gift'])]);
        $page = $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'])->assertOk();
        $this->assertSame([$id], array_column($page->json('data.funnels'), 'id'));
        $page->assertJsonPath('data.currency', 'GBP')->assertJsonPath('data.stock.11.0', 40)->assertJsonPath('data.stock.21.0', 40);
        $this->assertSame([11, 21], array_column($page->json('data.funnels.0.items'), 'variant_id'));

        // 2. The app sends the impression, then the shopper accepts.
        $this->postJson('/api/v1/bundle-offers/events', ['events' => [['funnel_id' => $id, 'type' => 'impression'], ['funnel_id' => $id, 'type' => 'accept']]])->assertOk()->assertJsonPath('data.recorded', 2);

        // 3. The cart now holds the trigger product and the accepted offer (carrying the funnel attribute).
        $attributes = [['key' => '_zb_funnel', 'value' => (string) $id], ['key' => '_zb_placement', 'value' => 'mobile']];
        $this->mockCart([['product' => 100], ['product' => 11, 'attributes' => $attributes]]);
        $this->mockProducts([$this->productNode(100, ['Gift']), $this->productNode(11)]);
        $cart = $this->postJson('/api/v1/bundle-offers', ['type' => 'cart', 'cart_id' => 'gid://shopify/Cart/abc'])->assertOk();
        $this->assertSame([$id], array_column($cart->json('data.funnels'), 'id'));

        // 4. Checkout and the order webhook credit the funnel, once, even when the webhook is retried.
        $this->postJson('/api/v1/bundle-offers/events', ['events' => [['funnel_id' => $id, 'type' => 'checkout']]])->assertOk();
        $order = ['id' => 5001, 'name' => '#1001', 'currency' => 'GBP', 'total_price' => '58.00', 'created_at' => now()->toIso8601String(), 'line_items' => [
            ['price' => '40.00', 'quantity' => 1, 'properties' => []],
            ['price' => '20.00', 'quantity' => 1, 'properties' => [['name' => '_zb_funnel', 'value' => (string) $id], ['name' => '_zb_placement', 'value' => 'mobile']], 'discount_allocations' => [['amount' => '2.00']]],
        ]];
        $this->assertSame(1, app(FunnelTrackingService::class)->recordOrder($order));
        $this->assertSame(0, app(FunnelTrackingService::class)->recordOrder($order));

        $stat = FunnelStat::query()->where('funnel_id', $id)->firstOrFail();
        $this->assertSame([1, 1, 0, 1, 1], [(int) $stat->impressions, (int) $stat->accepts, (int) $stat->rejects, (int) $stat->checkout_initiates, (int) $stat->conversions]);
        $this->assertEqualsWithDelta(18.0, (float) $stat->revenue, 0.001);
        $row = FunnelOrder::query()->where('funnel_id', $id)->firstOrFail();
        $this->assertSame('mobile', $row->placement);
        $this->assertEqualsWithDelta(2.0, (float) $row->discount_amount, 0.001);
    }

    public function test_an_admin_change_reaches_the_mobile_app_at_once(): void
    {
        $id = $this->saveFunnel(['name' => 'Live'])->assertOk()->json('data.id');
        $this->assertSame([$id], $this->mobileProduct(100));

        $this->admin('POST', "/funnels/{$id}/status", ['status' => 'inactive'])->assertOk();
        $this->assertSame([], $this->mobileProduct(100), 'paused funnel still offered');

        $this->admin('POST', "/funnels/{$id}/status", ['status' => 'active'])->assertOk();
        $this->assertSame([$id], $this->mobileProduct(100), 'resumed funnel missing');

        $this->admin('PUT', "/funnels/{$id}", ['name' => 'Live', 'status' => 'active', 'trigger' => ['all' => false, 'tags' => ['gem']], 'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage'], 'cart_page' => ['enabled' => false]], 'settings' => ['variant_selection' => 'separate'], 'items' => [
            ['variant_id' => self::variantId(11), 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10],
            ['variant_id' => self::variantId(21), 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10],
        ]])->assertOk();
        $this->assertSame([], $this->mobileProduct(100, ['other']), 'old trigger still matches');
        $this->assertSame([$id], $this->mobileProduct(100, ['GEM']), 'new trigger not matching');

        $this->admin('DELETE', "/funnels/{$id}")->assertOk();
        $this->assertSame([], $this->mobileProduct(100, ['GEM']), 'deleted funnel still offered');
    }

    public function test_a_cart_line_keeps_its_funnel_described_while_the_offer_runs_but_not_after_it_is_paused_or_deleted(): void
    {
        $id = $this->saveFunnel(['trigger' => ['all' => false, 'tags' => ['gift']], 'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage'], 'cart_page' => ['enabled' => false]]])->assertOk()->json('data.id');
        $this->mockCart([['product' => 11, 'attributes' => [['key' => '_zb_funnel', 'value' => (string) $id]]]]);
        $this->mockProducts([$this->productNode(11)]);
        $request = fn () => $this->postJson('/api/v1/bundle-offers', ['type' => 'cart', 'cart_id' => 'gid://shopify/Cart/abc']);

        // Named by the line although the cart holds no gift product and the funnel has no cart-page placement.
        $this->assertSame([$id], $this->ids($request()));

        $this->admin('POST', "/funnels/{$id}/status", ['status' => 'inactive'])->assertOk();
        $this->assertSame([], $this->ids($request()), 'a paused funnel must not be described to the cart');
    }

    // ---------------------------------------------------------------- the cart's attribute edge cases

    /**
     * @return array<string, array{0: array<int, array{key: string, value: string}>, 1: bool}>
     */
    public static function funnelAttributes(): array
    {
        return [
            'proper id' => [[['key' => '_zb_funnel', 'value' => '%id%']], true],
            'id with spaces' => [[['key' => '_zb_funnel', 'value' => ' %id% ']], true],
            'other key' => [[['key' => 'zb_funnel', 'value' => '%id%']], false],
            'wrong case key' => [[['key' => '_ZB_FUNNEL', 'value' => '%id%']], false],
            'text value' => [[['key' => '_zb_funnel', 'value' => 'abc']], false],
            'zero' => [[['key' => '_zb_funnel', 'value' => '0']], false],
            'negative' => [[['key' => '_zb_funnel', 'value' => '-%id%']], false],
            'empty' => [[['key' => '_zb_funnel', 'value' => '']], false],
            'unknown funnel' => [[['key' => '_zb_funnel', 'value' => '987654']], false],
            'no attributes' => [[], false],
            'garbage entries' => [[['nope' => 1], ['key' => '_zb_funnel']], false],
        ];
    }

    /**
     * @dataProvider funnelAttributes
     */
    public function test_the_funnel_attribute_on_a_cart_line(array $attributes, bool $named): void
    {
        $id = $this->saveFunnel(['trigger' => ['all' => false, 'tags' => ['never']]])->assertOk()->json('data.id');
        $attributes = json_decode(str_replace('%id%', (string) $id, json_encode($attributes)), true);
        $this->mockCart([['product' => 100, 'attributes' => $attributes]]);
        $this->mockProducts([$this->productNode(100)]);

        $ids = $this->ids($this->postJson('/api/v1/bundle-offers', ['type' => 'cart', 'cart_id' => 'gid://shopify/Cart/abc']));

        $this->assertSame($named ? [$id] : [], $ids);
    }

    public function test_one_funnel_on_several_lines_is_returned_once_and_two_funnels_in_one_cart_both_are(): void
    {
        $a = $this->saveFunnel(['trigger' => ['all' => false, 'tags' => ['never']]], 11, 21)->assertOk()->json('data.id');
        $b = $this->saveFunnel(['trigger' => ['all' => false, 'tags' => ['never']]], 31, 41)->assertOk()->json('data.id');
        $line = fn (int $p, int $f) => ['product' => $p, 'attributes' => [['key' => '_zb_funnel', 'value' => (string) $f]]];
        $this->mockCart([$line(11, $a), $line(21, $a), $line(31, $b)]);
        $this->mockProducts([$this->productNode(11), $this->productNode(21), $this->productNode(31)]);

        $this->assertSame([$a, $b], $this->ids($this->postJson('/api/v1/bundle-offers', ['type' => 'cart', 'cart_id' => 'gid://shopify/Cart/abc'])));
    }

    public function test_a_big_cart_is_resolved_in_batches(): void
    {
        $this->saveFunnel(['trigger' => ['all' => false, 'tags' => ['late']]])->assertOk();
        $lines = array_map(fn ($i) => ['product' => 1000 + $i], range(1, 130));
        $nodes = array_map(fn ($i) => $this->productNode(1000 + $i, $i === 130 ? ['Late'] : []), range(1, 130));
        $this->mockCart($lines);
        $this->mockProducts($nodes);

        $this->assertCount(1, $this->ids($this->postJson('/api/v1/bundle-offers', ['type' => 'cart', 'cart_id' => 'gid://shopify/Cart/abc'])), 'the 130th line must still count');
    }

    // ---------------------------------------------------------------- stock

    public function test_stock_is_reported_for_tracked_variants_including_sold_out_ones(): void
    {
        $this->stockOf = [11 => 0, 21 => null];
        $this->saveFunnel()->assertOk();
        $this->mockProducts([$this->productNode(100)]);

        $stock = $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'])->assertOk()->json('data.stock');

        $this->assertSame([0, 0], $stock['11'], 'sold out must be reported, not dropped');
        $this->assertArrayNotHasKey('21', $stock, 'untracked variants are not reported');
    }

    public function test_a_stock_failure_still_serves_the_funnels_without_stock(): void
    {
        $this->saveFunnel()->assertOk();
        Cache::flush();
        $this->stockLookupFails = true;
        $this->mockProducts([$this->productNode(100)]);

        $response = $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'])->assertOk();

        $this->assertCount(1, $response->json('data.funnels'));
        $this->assertSame([], (array) $response->json('data.stock'));
    }

    // ---------------------------------------------------------------- scale and cost

    public function test_a_page_costs_a_fixed_number_of_queries_however_many_funnels_exist(): void
    {
        foreach (range(1, 60) as $i) {
            $this->saveFunnel(['name' => "F{$i}", 'trigger' => $i % 2 ? ['all' => false, 'tags' => ["t{$i}"]] : ['all' => true]], 5000 + $i * 2, 5001 + $i * 2)->assertOk();
        }
        $this->mockProducts([$this->productNode(100, ['t3'])]);
        $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'])->assertOk();

        Cache::forget('funnels.offer-context.100');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'])->assertOk();
        $queries = count(DB::getQueryLog());

        // 30 "all" funnels plus the one tagged t3.
        $this->assertCount(31, $response->json('data.funnels'));
        $this->assertLessThanOrEqual(15, $queries, "a product page ran {$queries} queries");
    }

    // ---------------------------------------------------------------- input abuse and failure

    /**
     * @return array<string, array{0: array<string, mixed>, 1: int}>
     */
    public static function badRequests(): array
    {
        return [
            'no body' => [[], 422],
            'unknown type' => [['type' => 'wishlist'], 422],
            'product without id' => [['type' => 'product'], 422],
            'product id not numeric' => [['type' => 'product', 'product_id' => 'abc'], 422],
            'product id array' => [['type' => 'product', 'product_id' => ['1']], 422],
            'product id too long' => [['type' => 'product', 'product_id' => str_repeat('1', 300)], 422],
            'cart without id' => [['type' => 'cart'], 422],
            'cart id too long' => [['type' => 'cart', 'cart_id' => str_repeat('a', 300)], 422],
            'cart id array' => [['type' => 'cart', 'cart_id' => ['a']], 422],
        ];
    }

    /**
     * @dataProvider badRequests
     */
    public function test_bad_requests_are_refused_with_a_422(array $body, int $status): void
    {
        $this->postJson('/api/v1/bundle-offers', $body)->assertStatus($status);
    }

    public function test_events_limits_and_unknown_funnels(): void
    {
        $id = $this->saveFunnel()->assertOk()->json('data.id');
        $event = fn ($funnel = null, $type = 'impression') => ['funnel_id' => $funnel ?? $id, 'type' => $type];

        $this->postJson('/api/v1/bundle-offers/events', ['events' => array_fill(0, 50, $event())])->assertOk()->assertJsonPath('data.recorded', 50);
        $this->postJson('/api/v1/bundle-offers/events', ['events' => array_fill(0, 51, $event())])->assertStatus(422);
        $this->postJson('/api/v1/bundle-offers/events', ['events' => [$event(0)]])->assertStatus(422);
        $this->postJson('/api/v1/bundle-offers/events', ['events' => [$event(-4)]])->assertStatus(422);
        $this->postJson('/api/v1/bundle-offers/events', ['events' => [['funnel_id' => 'x', 'type' => 'impression']]])->assertStatus(422);
        $this->postJson('/api/v1/bundle-offers/events', ['events' => [$event(null, 'Impression')]])->assertStatus(422);

        // A funnel that does not exist is accepted but counts for nothing, and creates no stat row.
        $this->postJson('/api/v1/bundle-offers/events', ['events' => [$event(424242)]])->assertOk()->assertJsonPath('data.recorded', 0);
        $this->assertSame(0, FunnelStat::query()->where('funnel_id', 424242)->count());

        // A deleted funnel still counts: its shoppers may still be in a cart.
        $this->admin('DELETE', "/funnels/{$id}")->assertOk();
        $this->postJson('/api/v1/bundle-offers/events', ['events' => [$event()]])->assertOk()->assertJsonPath('data.recorded', 1);
    }

    public function test_an_order_with_two_funnels_a_deleted_one_and_a_plain_line_is_attributed_per_funnel(): void
    {
        $a = $this->saveFunnel([], 11, 21)->assertOk()->json('data.id');
        $b = $this->saveFunnel([], 31, 41)->assertOk()->json('data.id');
        $line = fn ($funnel, $price = '10.00', $discount = '1.00') => ['price' => $price, 'quantity' => 2, 'properties' => [['name' => '_zb_funnel', 'value' => (string) $funnel]], 'discount_allocations' => [['amount' => $discount]]];

        $recorded = app(FunnelTrackingService::class)->recordOrder(['id' => 9, 'currency' => 'GBP', 'total_price' => '80', 'created_at' => now()->toIso8601String(), 'line_items' => [
            $line($a), $line($a, '5.00', '0.50'), $line($b), $line(999999), ['price' => '30.00', 'quantity' => 1, 'properties' => []], ['price' => '1', 'quantity' => 1],
        ]]);

        $this->assertSame(2, $recorded);
        $this->assertEqualsWithDelta(28.5, (float) FunnelOrder::query()->where('funnel_id', $a)->value('attributed_revenue'), 0.001);
        $this->assertEqualsWithDelta(1.5, (float) FunnelOrder::query()->where('funnel_id', $a)->value('discount_amount'), 0.001);
        $this->assertSame(0, FunnelOrder::query()->where('funnel_id', 999999)->count());
    }

    public function test_every_failure_of_shopify_fails_closed_but_a_missing_cart_is_a_404(): void
    {
        $this->saveFunnel()->assertOk();
        $cart = ['type' => 'cart', 'cart_id' => 'gid://shopify/Cart/abc'];

        // Products unreadable (no mock): empty feed, still 200 and success.
        $this->storefront->clearMocks();
        $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'])->assertOk()->assertJsonPath('data.funnels', []);

        // Cart readable but its products are not: empty feed too (not the cart's fault).
        $this->mockCart([['product' => 100]]);
        $this->postJson('/api/v1/bundle-offers', $cart)->assertOk()->assertJsonPath('data.funnels', []);

        // Cart gone: the one case that tells the app.
        $this->storefront->mockResponse('storefront/cart/get_cart', ['data' => ['cart' => null]]);
        $this->postJson('/api/v1/bundle-offers', $cart)->assertNotFound();
    }

    public function test_the_mobile_limit_is_per_address_and_shared_by_offers_and_events(): void
    {
        config(['bundles.feed.mobile_rate_limit_per_minute' => 3]);
        $this->saveFunnel()->assertOk();
        $this->mockProducts([$this->productNode(100)]);

        $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'])->assertOk();
        $this->postJson('/api/v1/bundle-offers/events', ['events' => [['funnel_id' => 1, 'type' => 'impression']]])->assertOk();
        $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'])->assertOk();
        // The fourth call of any kind from this address is refused: an app must treat a 429 as "show nothing".
        $this->postJson('/api/v1/bundle-offers/events', ['events' => [['funnel_id' => 1, 'type' => 'impression']]])->assertStatus(429);
    }

    public function test_the_feed_entries_stay_one_per_funnel_after_all_the_journeys(): void
    {
        $this->saveFunnel()->assertOk();
        $this->mobileProduct(100);
        $this->mobileProduct(100);

        $this->assertSame(Funnel::query()->count(), FunnelFeedEntry::query()->count());
    }
}
