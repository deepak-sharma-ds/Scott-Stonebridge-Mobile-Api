<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use App\Services\Funnels\FeedPublisher;
use App\Services\Funnels\FeedStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * Live stock of the Storefront Feed (ADR 0033, ticket 05): read from Shopify, kept 60 seconds per variant.
 */
class FeedStockTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    /** @var array<int, array{tracked: bool, quantity: int, policy: string}> */
    protected array $shopify = [];

    protected bool $shopifyFails = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        Cache::flush();
        RateLimiter::clear('feed:127.0.0.1');

        $this->shopify = [
            11 => ['tracked' => true, 'quantity' => 5, 'policy' => 'DENY'],
            21 => ['tracked' => true, 'quantity' => 0, 'policy' => 'CONTINUE'],
            31 => ['tracked' => false, 'quantity' => 0, 'policy' => 'DENY'],
        ];

        Http::fake(['*/admin/api/*/graphql.json' => function (Request $request) {
            $query = $request['query'] ?? '';

            if (str_contains($query, 'nodes(ids')) {
                if ($this->shopifyFails) {
                    return Http::response(['errors' => [['message' => 'Throttled']]]);
                }

                $nodes = collect($request['variables']['ids'])->map(fn (string $gid) => $this->node($gid))->all();

                return Http::response(['data' => ['nodes' => $nodes]]);
            }

            return Http::response(['data' => match (true) {
                str_contains($query, 'currentAppInstallation') => ['currentAppInstallation' => ['id' => 'gid://shopify/AppInstallation/1']],
                str_contains($query, 'currencyCode') => ['shop' => ['currencyCode' => 'GBP']],
                default => ['metafieldsSet' => ['metafields' => [], 'userErrors' => []]],
            }]);
        }]);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function node(string $gid): ?array
    {
        $variant = $this->shopify[(int) basename($gid)] ?? null;

        if ($variant === null) {
            return null;
        }

        return [
            'id' => $gid, 'title' => 'T', 'sku' => 'S', 'price' => '10.00', 'inventoryQuantity' => $variant['quantity'],
            'inventoryPolicy' => $variant['policy'], 'inventoryItem' => ['tracked' => $variant['tracked']], 'availableForSale' => true,
            'product' => ['id' => 'gid://shopify/Product/1', 'title' => 'P', 'handle' => 'p', 'status' => 'ACTIVE', 'tags' => []],
        ];
    }

    protected function stock(): FeedStock
    {
        return app(FeedStock::class);
    }

    protected function variantCalls(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'nodes(ids'))->count();
    }

    /**
     * @param  array<int, int>  $variants
     */
    protected function publishedFunnel(array $variants): Funnel
    {
        $funnel = Funnel::create([
            'shop_domain' => self::SHOP, 'name' => 'F', 'status' => Funnel::ACTIVE, 'trigger' => ['all' => true],
            'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']], 'settings' => ['variant_selection' => 'separate'],
            'design' => [], 'translations' => [],
        ]);
        foreach ($variants as $position => $variant) {
            $funnel->items()->create([
                'product_id' => 'gid://shopify/Product/1', 'variant_id' => self::variantId($variant), 'product_title' => 'P',
                'variant_title' => 'Default Title', 'price' => 10, 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10, 'position' => $position,
            ]);
        }
        app(FeedPublisher::class)->publish($funnel->load('items'));

        return $funnel;
    }

    protected function askFeed(): TestResponse
    {
        $query = ['shop' => self::SHOP, 'timestamp' => (string) time()];
        $query['signature'] = hash_hmac('sha256', 'shop='.self::SHOP.'timestamp='.$query['timestamp'], self::SECRET);

        return $this->postJson('/api/bundle-app/proxy/funnels?'.http_build_query($query), ['type' => 'product', 'product' => ['id' => 5]]);
    }

    public function test_only_tracked_variants_are_listed_with_quantity_and_continue_selling(): void
    {
        $this->assertSame(['11' => [5, 0], '21' => [0, 1]], $this->stock()->forVariants([11, 21, 31, 99]));
    }

    public function test_nothing_is_asked_for_when_there_are_no_variants(): void
    {
        $this->assertSame([], $this->stock()->forVariants([]));
        $this->assertSame(0, $this->variantCalls());
    }

    public function test_a_second_request_within_a_minute_makes_no_call_and_one_after_a_minute_does(): void
    {
        $this->stock()->forVariants([11, 21]);
        $this->assertSame(1, $this->variantCalls());

        $this->travel(59)->seconds();
        $this->stock()->forVariants([11, 21]);
        $this->assertSame(1, $this->variantCalls());

        $this->shopify[11]['quantity'] = 2;
        $this->travel(2)->seconds();
        $this->assertSame(['11' => [2, 0], '21' => [0, 1]], $this->stock()->forVariants([11, 21]));
        $this->assertSame(2, $this->variantCalls());
    }

    public function test_cached_and_cold_variants_make_one_call_for_the_cold_ones_only(): void
    {
        $this->stock()->forVariants([11]);

        $this->stock()->forVariants([11, 21, 31]);

        $calls = Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'nodes(ids'));
        $this->assertCount(2, $calls);
        $this->assertEqualsCanonicalizing(
            ['gid://shopify/ProductVariant/21', 'gid://shopify/ProductVariant/31'],
            $calls->last()[0]['variables']['ids'],
        );
    }

    public function test_an_untracked_or_unknown_variant_is_remembered_and_not_asked_for_again(): void
    {
        $this->stock()->forVariants([31, 99]);
        $this->stock()->forVariants([31, 99]);

        $this->assertSame(1, $this->variantCalls());
    }

    public function test_when_shopify_fails_the_older_values_are_served_and_the_rest_left_out(): void
    {
        $this->stock()->forVariants([11]);
        $this->travel(61)->seconds();
        $this->shopifyFails = true;

        $this->assertSame(['11' => [5, 0]], $this->stock()->forVariants([11, 21]));
    }

    public function test_a_failure_is_logged_once_a_minute(): void
    {
        Log::spy();
        $this->shopifyFails = true;

        $this->stock()->forVariants([11]);
        $this->stock()->forVariants([21]);

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_a_request_that_cannot_get_the_lock_serves_older_values_and_makes_no_call(): void
    {
        $this->stock()->forVariants([11]);
        $this->travel(61)->seconds();
        $callsBefore = $this->variantCalls();

        $lock = Cache::lock('funnels.stock.lock.'.md5(self::SHOP).'.'.md5('11'), 15);
        $this->assertTrue($lock->get());

        $this->assertSame(['11' => [5, 0]], $this->stock()->forVariants([11]));
        $this->assertSame($callsBefore, $this->variantCalls());

        $lock->release();
    }

    public function test_the_feed_response_carries_the_stock_of_the_returned_funnels_variants(): void
    {
        $this->publishedFunnel([11, 31]);

        $this->askFeed()->assertOk()->assertJsonPath('stock', ['11' => [5, 0]]);
    }

    public function test_a_failing_stock_read_never_fails_the_feed(): void
    {
        $this->shopifyFails = true;
        $funnel = $this->publishedFunnel([11]);

        $this->askFeed()->assertOk()->assertJsonPath('funnels.0.id', $funnel->id)->assertJsonPath('stock', []);
    }
}
