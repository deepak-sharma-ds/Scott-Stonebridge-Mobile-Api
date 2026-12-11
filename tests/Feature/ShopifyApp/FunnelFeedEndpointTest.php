<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use App\Services\Funnels\FeedMatcher;
use App\Services\Funnels\FeedPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * The Storefront Feed endpoint (ADR 0033, ticket 04): the funnels that can apply to a page.
 */
class FunnelFeedEndpointTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected FeedPublisher $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        $this->feed = app(FeedPublisher::class);
        Cache::flush();
        RateLimiter::clear('feed:127.0.0.1');

        Http::fake(['*/admin/api/*/graphql.json' => fn (Request $request) => Http::response(['data' => match (true) {
            str_contains($request['query'] ?? '', 'currentAppInstallation') => ['currentAppInstallation' => ['id' => 'gid://shopify/AppInstallation/1']],
            str_contains($request['query'] ?? '', 'currencyCode') => ['shop' => ['currencyCode' => 'GBP']],
            default => ['metafieldsSet' => ['metafields' => [], 'userErrors' => []]],
        }])]);
    }

    /**
     * A published funnel (stored and in the feed). `$trigger` and `$placements` are the stored sections.
     *
     * @param  array<string, mixed>  $trigger
     * @param  array<string, mixed>  $placements
     * @param  array<string, mixed>  $settings
     */
    protected function published(array $trigger = ['all' => true], array $placements = ['product_page' => ['enabled' => true, 'style' => 'inpage']], array $settings = [], string $shop = self::SHOP): Funnel
    {
        $funnel = Funnel::create([
            'shop_domain' => $shop, 'name' => 'Funnel', 'status' => Funnel::ACTIVE, 'trigger' => $trigger, 'placements' => $placements,
            'settings' => $settings + ['variant_selection' => 'separate'], 'design' => [], 'translations' => [],
        ]);
        foreach ([1, 2] as $n) {
            $funnel->items()->create([
                'product_id' => "gid://shopify/Product/{$n}", 'variant_id' => self::variantId($n * 10 + 1), 'product_title' => "Product {$n}",
                'variant_title' => 'Default Title', 'price' => 20, 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10, 'position' => $n,
            ]);
        }
        $this->feed->publish($funnel->load('items'));

        return $funnel;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, string>  $headers
     * @param  array<string, string>|null  $query
     */
    protected function ask(array $context, array $headers = [], ?array $query = null): TestResponse
    {
        $query ??= ['shop' => self::SHOP, 'timestamp' => (string) time()];
        ksort($query);
        $message = implode('', array_map(fn ($key, $value) => "{$key}={$value}", array_keys($query), $query));
        $query['signature'] = hash_hmac('sha256', $message, self::SECRET);

        return $this->postJson('/api/bundle-app/proxy/funnels?'.http_build_query($query), $context, $headers);
    }

    /**
     * @param  array<string, mixed>  $product
     * @return array<string, mixed>
     */
    protected function productContext(array $product = [], array $extra = []): array
    {
        return ['type' => 'product', 'product' => $product + ['id' => 100, 'handle' => 'x', 'tags' => [], 'collections' => []]] + $extra;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    protected function cartContext(array $items, int $total = 1000, array $extra = []): array
    {
        return ['type' => 'cart', 'cart' => ['total' => $total, 'items' => array_map(fn ($i) => $i + ['variant_id' => 1, 'quantity' => 1, 'tags' => [], 'collections' => []], $items)]] + $extra;
    }

    /**
     * @return array<int, int>
     */
    protected function ids(TestResponse $response): array
    {
        return array_column($response->assertOk()->json('funnels'), 'id');
    }

    public function test_the_response_has_the_contracted_shape(): void
    {
        $funnel = $this->published();
        $this->feed->touch();

        $response = $this->ask($this->productContext())->assertOk();

        $response->assertJsonPath('format', 2)
            ->assertJsonPath('version', $this->feed->version())
            ->assertJsonPath('currency', 'GBP')
            ->assertJsonCount(1, 'funnels')
            ->assertJsonPath('funnels.0.id', $funnel->id)
            ->assertJsonPath('funnels.0.items.0.variant_id', 11);
        $this->assertSame('{}', json_encode($response->json('stock') ?: new \stdClass));
        $this->assertStringContainsString('"stock":{}', $response->getContent());
    }

    public function test_a_product_page_gets_funnels_by_all_product_collection_and_tag(): void
    {
        $all = $this->published(['all' => true]);
        $byProduct = $this->published(['all' => false, 'products' => [['id' => 'gid://shopify/Product/100']]]);
        $byCollection = $this->published(['all' => false, 'collections' => [['id' => 'gid://shopify/Collection/7']]]);
        $byTag = $this->published(['all' => false, 'tags' => ['Crystal']]);
        $this->published(['all' => false, 'products' => [['id' => 'gid://shopify/Product/999']], 'collections' => [['id' => 'gid://shopify/Collection/8']], 'tags' => ['other']]);

        $this->assertSame([$all->id], $this->ids($this->ask($this->productContext(['id' => 555]))));
        $this->assertSame([$all->id, $byProduct->id], $this->ids($this->ask($this->productContext(['id' => 100]))));
        $this->assertSame([$all->id, $byCollection->id], $this->ids($this->ask($this->productContext(['id' => 555, 'collections' => [3, 7]]))));
        $this->assertSame([$all->id, $byTag->id], $this->ids($this->ask($this->productContext(['id' => 555, 'tags' => ['crystal', 'x']]))));
        $this->assertSame([$all->id, $byTag->id], $this->ids($this->ask($this->productContext(['id' => 555, 'tags' => ['CRYSTAL']]))));
    }

    public function test_a_product_page_never_gets_a_funnel_without_the_product_page_placement(): void
    {
        $this->published(['all' => true], ['product_page' => ['enabled' => false], 'cart_page' => ['enabled' => true]]);
        $this->published(['all' => true], ['product_page' => ['enabled' => false]]);

        $this->assertSame([], $this->ids($this->ask($this->productContext())));
    }

    public function test_a_cart_page_gets_funnels_by_all_cart_value_and_any_item(): void
    {
        $cart = ['product_page' => ['enabled' => false], 'cart_page' => ['enabled' => true]];
        $all = $this->published(['all' => true], $cart);
        $value = $this->published(['all' => false, 'cart_value' => ['enabled' => true, 'min' => 50]], $cart);
        $byProduct = $this->published(['all' => false, 'products' => [['id' => 'gid://shopify/Product/100']]], $cart);
        $byCollection = $this->published(['all' => false, 'collections' => [['id' => 'gid://shopify/Collection/7']]], $cart);
        $byTag = $this->published(['all' => false, 'tags' => ['Crystal']], $cart);
        $this->published(['all' => false, 'products' => [['id' => 'gid://shopify/Product/999']]], $cart);
        $this->published(['all' => true], ['product_page' => ['enabled' => true], 'cart_page' => ['enabled' => false]]);

        $items = [['id' => 1], ['id' => 100], ['id' => 2, 'collections' => [7]], ['id' => 3, 'tags' => ['crystal']]];
        $this->assertSame([$all->id, $value->id, $byProduct->id, $byCollection->id, $byTag->id], $this->ids($this->ask($this->cartContext($items))));
        $this->assertSame([$all->id, $value->id], $this->ids($this->ask($this->cartContext([['id' => 5]]))));
    }

    public function test_an_empty_cart_gets_no_page_funnels(): void
    {
        $this->published(['all' => true], ['cart_page' => ['enabled' => true]]);

        $this->assertSame([], $this->ids($this->ask($this->cartContext([]))));
    }

    public function test_the_funnels_in_the_cart_are_always_returned_whatever_their_trigger(): void
    {
        $off = ['product_page' => ['enabled' => false]];
        $named = $this->published(['all' => false, 'products' => [['id' => 'gid://shopify/Product/999']]], $off);
        $this->published(['all' => false, 'products' => [['id' => 'gid://shopify/Product/998']]], $off);

        $this->assertSame([$named->id], $this->ids($this->ask($this->productContext([], ['cart_funnels' => [$named->id]]))));
        $this->assertSame([$named->id], $this->ids($this->ask($this->cartContext([['id' => 1]], 1000, ['cart_funnels' => [$named->id]]))));
        $this->assertSame([$named->id], $this->ids($this->ask(['type' => 'guard', 'cart_funnels' => [$named->id]])));
        $this->assertSame([], $this->ids($this->ask(['type' => 'guard'])));
    }

    public function test_a_funnel_that_is_not_published_is_never_returned_even_when_named(): void
    {
        $gone = $this->published();
        $this->feed->unpublish($gone);

        $this->assertSame([], $this->ids($this->ask($this->productContext([], ['cart_funnels' => [$gone->id]]))));
        $this->assertSame([], $this->ids($this->ask(['type' => 'guard', 'cart_funnels' => [$gone->id, 12345]])));
    }

    public function test_a_page_match_is_returned_only_inside_its_schedule(): void
    {
        $this->travelTo(now()->setDate(2027, 6, 15)->setTime(12, 0));
        $running = $this->published(['all' => true], settings: ['starts_at' => '2027-06-14T00:00:00+00:00', 'ends_at' => '2027-06-16T00:00:00+00:00']);
        $later = $this->published(['all' => true], settings: ['starts_at' => '2027-06-16T00:00:00+00:00']);
        $this->published(['all' => true], settings: ['ends_at' => '2027-06-14T00:00:00+00:00']);
        $open = $this->published(['all' => true]);

        $this->assertSame([$running->id, $open->id], $this->ids($this->ask($this->productContext())));

        $this->travelTo(now()->addDays(2));
        $this->assertSame([$later->id, $open->id], $this->ids($this->ask($this->productContext())));
    }

    public function test_a_named_funnel_is_returned_even_outside_its_schedule(): void
    {
        $ended = $this->published(['all' => true], settings: ['ends_at' => '2020-01-01T00:00:00+00:00']);

        $this->assertSame([], $this->ids($this->ask($this->productContext())));
        $this->assertSame([$ended->id], $this->ids($this->ask(['type' => 'guard', 'cart_funnels' => [$ended->id]])));
    }

    public function test_another_shops_funnels_are_never_returned(): void
    {
        $this->published(['all' => true], shop: 'other.myshopify.com');

        $this->assertSame([], $this->ids($this->ask($this->productContext())));
    }

    public function test_two_hundred_published_funnels_cost_one_query_and_only_the_matches_come_back(): void
    {
        foreach (range(1, 200) as $n) {
            $this->published(['all' => false, 'products' => [['id' => 'gid://shopify/Product/'.(1000 + $n)]], 'tags' => ["tag-{$n}"]]);
        }
        $wanted = $this->published(['all' => false, 'products' => [['id' => 'gid://shopify/Product/1005']]]);
        $this->feed->touch();

        DB::enableQueryLog();
        $response = $this->ask($this->productContext(['id' => 1005, 'tags' => ['tag-7']]));
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'funnel_feed_'));
        DB::disableQueryLog();

        $this->assertCount(3, $this->ids($response));
        $this->assertContains($wanted->id, $this->ids($response));
        $this->assertCount(1, $queries, $queries->implode("\n"));
    }

    public function test_an_invalid_signature_is_refused(): void
    {
        $this->published();

        $this->postJson('/api/bundle-app/proxy/funnels?shop='.self::SHOP.'&timestamp='.time().'&signature=bad', $this->productContext())->assertUnauthorized();
        $this->postJson('/api/bundle-app/proxy/funnels', $this->productContext())->assertUnauthorized();
    }

    public function test_a_malformed_body_is_refused(): void
    {
        $this->ask(['type' => 'nonsense'])->assertUnprocessable();
        $this->ask(['type' => 'product'])->assertUnprocessable();
        $this->ask(['type' => 'cart'])->assertUnprocessable();
        $this->ask($this->productContext(['id' => 'abc']))->assertUnprocessable();
        $this->ask($this->productContext(['tags' => 'x']))->assertUnprocessable();
        $this->ask([])->assertUnprocessable();
    }

    public function test_a_body_over_the_limit_is_refused(): void
    {
        config(['bundles.feed.max_body_bytes' => 100]);

        $this->ask($this->productContext(['tags' => array_fill(0, 40, 'a-long-tag-name')]))->assertStatus(413);
    }

    public function test_a_text_plain_body_is_accepted(): void
    {
        $funnel = $this->published();
        $query = ['shop' => self::SHOP, 'timestamp' => (string) time()];
        $query['signature'] = hash_hmac('sha256', 'shop='.self::SHOP.'timestamp='.$query['timestamp'], self::SECRET);

        $response = $this->call('POST', '/api/bundle-app/proxy/funnels?'.http_build_query($query), [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode($this->productContext()));

        $this->assertSame([$funnel->id], $this->ids($response));
    }

    public function test_an_internal_error_answers_an_empty_feed_not_an_error(): void
    {
        $this->published();
        $this->mock(FeedMatcher::class, fn ($mock) => $mock->shouldReceive('match')->andThrow(new \RuntimeException('Boom')));

        $response = $this->ask($this->productContext())->assertOk();

        $response->assertJsonPath('funnels', [])->assertJsonPath('format', 2);
        $this->assertStringContainsString('"stock":{}', $response->getContent());
    }

    public function test_many_matches_on_one_page_are_logged(): void
    {
        config(['bundles.feed.warn_matches' => 2]);
        Log::spy();
        foreach (range(1, 3) as $ignored) {
            $this->published(['all' => true]);
        }

        $this->assertCount(3, $this->ids($this->ask($this->productContext())));

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_the_limit_applies_per_shopper_address_not_per_store(): void
    {
        config(['bundles.feed.rate_limit_per_minute' => 2]);
        $this->published();
        $first = ['X-Forwarded-For' => '203.0.113.10'];
        $second = ['X-Forwarded-For' => '203.0.113.11, 10.0.0.1'];
        foreach (['203.0.113.10', '203.0.113.11'] as $address) {
            RateLimiter::clear('feed:'.$address);
        }

        $this->ask($this->productContext(), $first)->assertOk();
        $this->ask($this->productContext(), $first)->assertOk();
        $this->ask($this->productContext(), $first)->assertStatus(429);

        $this->ask($this->productContext(), $second)->assertOk();
        $this->ask($this->productContext(), $second)->assertOk();
        $this->ask($this->productContext(), $second)->assertStatus(429);
    }
}
