<?php

namespace Tests\Feature\ShopifyApp;

use App\Contracts\Services\ShopServiceInterface;
use App\Contracts\Shopify\StorefrontApiClientInterface;
use App\DTOs\Cart\CartLineItemDTO;
use App\Models\Funnels\Funnel;
use App\Models\Funnels\FunnelFeedEntry;
use App\Models\Funnels\FunnelStat;
use App\Services\Funnels\FeedPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\Mocks\MockShopifyClient;
use Tests\TestCase;

/**
 * The bundle funnels for the mobile app (ADR 0033): POST /api/v1/bundle-offers and its events.
 */
class MobileBundleOffersTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected MockShopifyClient $storefront;

    protected FeedPublisher $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        Cache::flush();
        RateLimiter::clear('offers:127.0.0.1');
        $this->feed = app(FeedPublisher::class);

        $this->storefront = new MockShopifyClient;
        $this->app->instance(StorefrontApiClientInterface::class, $this->storefront);

        Http::fake(['*/admin/api/*/graphql.json' => fn (Request $request) => Http::response(['data' => match (true) {
            str_contains($request['query'] ?? '', 'currentAppInstallation') => ['currentAppInstallation' => ['id' => 'gid://shopify/AppInstallation/1']],
            str_contains($request['query'] ?? '', 'currencyCode') => ['shop' => ['currencyCode' => 'GBP']],
            default => ['metafieldsSet' => ['metafields' => [], 'userErrors' => []]],
        }])]);
    }

    /**
     * @param  array<string, mixed>  $trigger
     * @param  array<string, mixed>  $placements
     */
    protected function published(array $trigger, array $placements = ['product_page' => ['enabled' => true, 'style' => 'inpage'], 'cart_page' => ['enabled' => true]]): Funnel
    {
        $funnel = Funnel::create([
            'shop_domain' => self::SHOP, 'name' => 'Funnel', 'status' => Funnel::ACTIVE, 'trigger' => $trigger, 'placements' => $placements,
            'settings' => ['variant_selection' => 'separate'], 'design' => [], 'translations' => [],
        ]);
        $funnel->items()->create([
            'product_id' => 'gid://shopify/Product/9', 'variant_id' => self::variantId(91), 'product_title' => 'Offer', 'variant_title' => 'Default Title',
            'price' => 20, 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10, 'position' => 1,
        ]);
        $this->feed->publish($funnel->load('items'));

        return $funnel;
    }

    /**
     * @param  array<int, string>  $tags
     * @param  array<int, int>  $collections
     */
    protected function productNode(int $id, array $tags = [], array $collections = []): array
    {
        return ['id' => "gid://shopify/Product/{$id}", 'tags' => $tags, 'collections' => ['edges' => array_map(fn ($c) => ['node' => ['id' => "gid://shopify/Collection/{$c}"]], $collections)]];
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     */
    protected function mockProducts(array $nodes): void
    {
        $this->storefront->mockResponse('storefront/products/get_bundle_offer_context', ['data' => ['nodes' => $nodes]]);
    }

    /**
     * @param  array<int, array{product: int, attributes?: array<int, array{key: string, value: string}>}>  $lines
     */
    protected function mockCart(array $lines): void
    {
        $this->storefront->mockResponse('storefront/cart/get_cart', ['data' => ['cart' => [
            'id' => 'gid://shopify/Cart/abc?key=k', 'checkoutUrl' => 'https://shop.test/cart/c/abc?key=k',
            'lines' => ['edges' => array_map(fn ($line, $i) => ['node' => [
                'id' => "gid://shopify/CartLine/{$i}", 'quantity' => 1, 'attributes' => $line['attributes'] ?? [],
                'merchandise' => ['id' => 'gid://shopify/ProductVariant/'.($line['product'] * 10), 'title' => 'V', 'product' => ['id' => "gid://shopify/Product/{$line['product']}", 'title' => 'P', 'handle' => 'p']],
            ]], $lines, array_keys($lines))],
            'cost' => ['subtotalAmount' => ['amount' => '10.00', 'currencyCode' => 'GBP'], 'totalAmount' => ['amount' => '10.00', 'currencyCode' => 'GBP']],
        ]]]);
    }

    /**
     * @return array<int, int>
     */
    protected function ids(TestResponse $response): array
    {
        return array_column($response->assertOk()->json('data.funnels'), 'id');
    }

    public function test_the_app_is_told_which_funnels_open_a_popup_on_add_to_cart(): void
    {
        $this->published(['all' => true], ['product_page' => ['enabled' => true, 'style' => 'inpage', 'popup_on_add_to_cart' => true]]);
        $this->mockProducts([$this->productNode(100)]);
        $response = $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => 'gid://shopify/Product/100']);
        $response->assertJsonPath('data.funnels.0.product_page', 'inpage')->assertJsonPath('data.funnels.0.popup_on_add', true);

        Funnel::query()->delete();
        FunnelFeedEntry::query()->delete();
        $this->published(['all' => true]);
        $this->mockProducts([$this->productNode(100)]);
        $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => 'gid://shopify/Product/100'])
            ->assertJsonPath('data.funnels.0.popup_on_add', false);
    }

    public function test_a_product_page_gets_its_funnels_and_the_feed_shape(): void
    {
        $match = $this->published(['all' => false, 'products' => [['id' => 'gid://shopify/Product/100']]]);
        $this->published(['all' => false, 'products' => [['id' => 'gid://shopify/Product/555']]]);
        $this->mockProducts([$this->productNode(100)]);

        $response = $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => 'gid://shopify/Product/100']);

        $this->assertSame([$match->id], $this->ids($response));
        $response->assertJsonPath('success', true)
            ->assertJsonPath('data.format', 2)
            ->assertJsonPath('data.currency', 'GBP')
            ->assertJsonPath('data.funnels.0.items.0.variant_id', 91)
            ->assertJsonStructure(['data' => ['format', 'version', 'currency', 'funnels', 'stock']]);
        $this->assertSame($this->feed->version(), $response->json('data.version'));
    }

    public function test_the_backend_reads_tags_and_collections_and_a_numeric_product_id_works(): void
    {
        $byCollection = $this->published(['all' => false, 'collections' => [['id' => 'gid://shopify/Collection/7']]]);
        $byTag = $this->published(['all' => false, 'tags' => ['Gift']]);
        $this->published(['all' => false, 'tags' => ['other']]);
        $this->mockProducts([$this->productNode(100, ['gift'], [7])]);

        $ids = $this->ids($this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100']));

        $this->assertSame([$byCollection->id, $byTag->id], $ids);
    }

    public function test_a_product_page_never_gets_a_cart_only_funnel(): void
    {
        $this->published(['all' => true], ['product_page' => ['enabled' => false], 'cart_page' => ['enabled' => true]]);
        $this->mockProducts([$this->productNode(100)]);

        $this->assertSame([], $this->ids($this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'])));
    }

    public function test_the_cart_gets_funnels_for_its_products(): void
    {
        $match = $this->published(['all' => false, 'tags' => ['gift']]);
        $this->published(['all' => false, 'tags' => ['none']]);
        $this->mockCart([['product' => 100], ['product' => 101]]);
        $this->mockProducts([$this->productNode(100, ['Gift']), $this->productNode(101)]);

        $ids = $this->ids($this->postJson('/api/v1/bundle-offers', ['type' => 'cart', 'cart_id' => 'gid://shopify/Cart/abc?key=k']));

        $this->assertSame([$match->id], $ids);
    }

    public function test_the_funnel_named_by_a_cart_line_is_returned_even_when_nothing_else_matches(): void
    {
        $named = $this->published(['all' => false, 'products' => [['id' => 'gid://shopify/Product/555']]]);
        $this->mockCart([['product' => 100, 'attributes' => [['key' => '_zb_funnel', 'value' => (string) $named->id], ['key' => 'note', 'value' => 'x']]]]);
        $this->mockProducts([$this->productNode(100)]);

        $this->assertSame([$named->id], $this->ids($this->postJson('/api/v1/bundle-offers', ['type' => 'cart', 'cart_id' => 'gid://shopify/Cart/abc'])));
    }

    public function test_an_empty_cart_gets_no_page_funnels(): void
    {
        $this->published(['all' => true]);
        $this->mockCart([]);
        $this->mockProducts([]);

        $this->assertSame([], $this->ids($this->postJson('/api/v1/bundle-offers', ['type' => 'cart', 'cart_id' => 'gid://shopify/Cart/abc'])));
    }

    public function test_an_unknown_cart_is_a_404(): void
    {
        $this->storefront->mockResponse('storefront/cart/get_cart', ['data' => ['cart' => null]]);

        $this->postJson('/api/v1/bundle-offers', ['type' => 'cart', 'cart_id' => 'gid://shopify/Cart/none'])->assertNotFound();
    }

    public function test_a_shopify_failure_answers_an_empty_feed_not_an_error(): void
    {
        $this->published(['all' => true]);
        // No mock configured: the storefront client throws.
        $response = $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100']);

        $this->assertSame([], $this->ids($response));
        $response->assertJsonPath('success', true)->assertJsonPath('data.currency', null);
    }

    public function test_a_product_shopify_does_not_know_gets_an_empty_feed(): void
    {
        $this->published(['all' => true]);
        $this->mockProducts([null]);

        $this->assertSame([], $this->ids($this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'])));
    }

    public function test_the_product_context_is_cached_between_requests(): void
    {
        $this->published(['all' => true]);
        $this->mockProducts([$this->productNode(100)]);

        $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'])->assertOk();
        $this->storefront->clearMocks();

        // The second request would fail (no mock) if it asked Shopify again; it still finds the funnel.
        $this->assertCount(1, $this->ids($this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'])));
    }

    /**
     * A storefront that prices variants per country, and counts how often it was asked.
     *
     * @param  array<string, array<int, array{0: string, 1: string}>>  $prices  country => [variant id => [amount, currency]]
     */
    protected function pricingStorefront(array $prices, bool $fail = false): object
    {
        $client = new class($prices, $fail) extends MockShopifyClient
        {
            public int $priceCalls = 0;

            public function __construct(protected array $prices, protected bool $fail) {}

            public function query(string $queryPath, array $variables = []): array
            {
                if ($queryPath !== 'storefront/products/get_variant_prices') {
                    return parent::query($queryPath, $variables);
                }
                $this->priceCalls++;
                if ($this->fail) {
                    throw new \RuntimeException('Shopify down');
                }

                return ['data' => ['nodes' => array_map(
                    fn ($id) => isset($this->prices[$variables['country']][(int) basename($id)])
                        ? ['id' => $id, 'price' => ['amount' => $this->prices[$variables['country']][(int) basename($id)][0], 'currencyCode' => $this->prices[$variables['country']][(int) basename($id)][1]]]
                        : null,
                    $variables['ids']
                )]];
            }
        };
        $this->app->instance(StorefrontApiClientInterface::class, $client);
        $this->storefront = $client;

        return $client;
    }

    protected function buyerIn(string $currency, array $prices, bool $fail = false): TestResponse
    {
        $this->mock(ShopServiceInterface::class, fn ($mock) => $mock->shouldReceive('isCurrencySupported')->andReturn(true));
        Cache::put('currency_to_country_map', ['GBP' => 'GB', 'INR' => 'IN', 'USD' => 'US'], 3600);
        $client = $this->pricingStorefront($prices, $fail);
        $client->mockResponse('storefront/products/get_bundle_offer_context', ['data' => ['nodes' => [$this->productNode(100)]]]);

        return $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'], ['X-Currency' => $currency]);
    }

    public function test_the_buyer_currency_and_rate_come_with_the_offers(): void
    {
        $this->published(['all' => true]);

        $response = $this->buyerIn('INR', ['GB' => [91 => ['20.00', 'GBP']], 'IN' => [91 => ['2150.00', 'INR']]]);

        $response->assertOk()->assertJsonPath('data.currency', 'GBP')->assertJsonPath('data.buyer.currency', 'INR');
        $this->assertEqualsWithDelta(107.5, $response->json('data.buyer.rate'), 0.000001);
    }

    public function test_a_buyer_in_the_shop_currency_needs_no_lookup(): void
    {
        $this->published(['all' => true]);

        $response = $this->buyerIn('GBP', []);

        $response->assertOk()->assertJsonPath('data.buyer.currency', 'GBP')->assertJsonPath('data.buyer.rate', 1);
        $this->assertSame(0, $this->storefront->priceCalls);
    }

    public function test_the_rate_is_kept_between_requests(): void
    {
        $this->published(['all' => true]);
        $prices = ['GB' => [91 => ['20.00', 'GBP']], 'IN' => [91 => ['2150.00', 'INR']]];
        $this->buyerIn('INR', $prices)->assertOk();
        $calls = $this->storefront->priceCalls;

        $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'], ['X-Currency' => 'INR'])->assertOk()->assertJsonPath('data.buyer.currency', 'INR');

        $this->assertSame(2, $calls);
        $this->assertSame($calls, $this->storefront->priceCalls);
    }

    public function test_the_dearest_offered_variant_sets_the_rate(): void
    {
        $funnel = $this->published(['all' => true]);
        $funnel->items()->create([
            'product_id' => 'gid://shopify/Product/8', 'variant_id' => self::variantId(81), 'product_title' => 'Dear', 'variant_title' => 'Default Title',
            'price' => 1400, 'quantity' => 1, 'discount_type' => 'none', 'discount_value' => 0, 'position' => 2,
        ]);
        $this->feed->publish($funnel->load('items'));

        $response = $this->buyerIn('INR', [
            'GB' => [91 => ['20.00', 'GBP'], 81 => ['1400.00', 'GBP']],
            'IN' => [91 => ['2000.00', 'INR'], 81 => ['150500.00', 'INR']],
        ]);

        $this->assertEqualsWithDelta(107.5, $response->json('data.buyer.rate'), 0.000001);
    }

    public function test_a_market_shopify_does_not_serve_is_shown_in_the_shop_currency(): void
    {
        $this->published(['all' => true]);

        $response = $this->buyerIn('INR', ['GB' => [91 => ['20.00', 'GBP']], 'IN' => [91 => ['20.00', 'GBP']]]);

        $response->assertOk()->assertJsonPath('data.buyer.currency', 'GBP')->assertJsonPath('data.buyer.rate', 1);
    }

    public function test_when_the_prices_cannot_be_read_the_offers_still_come_with_no_rate(): void
    {
        $this->published(['all' => true]);

        $response = $this->buyerIn('INR', [], true);

        $response->assertOk()->assertJsonPath('data.buyer.currency', 'INR')->assertJsonPath('data.buyer.rate', null);
        $this->assertCount(1, $response->json('data.funnels'));
    }

    public function test_an_answer_without_funnels_has_no_rate_to_give(): void
    {
        $response = $this->buyerIn('INR', []);

        $response->assertOk()->assertJsonPath('data.funnels', [])->assertJsonPath('data.buyer.currency', 'INR')->assertJsonPath('data.buyer.rate', null);
        $this->assertSame(0, $this->storefront->priceCalls);
    }

    /**
     * A storefront that answers the quote cart with `$cart` (or fails / refuses) and records what it was asked.
     *
     * @param  array<string, mixed>|null  $cart  null makes Shopify fail
     */
    protected function quotingStorefront(?array $cart, array $userErrors = []): object
    {
        $client = new class($cart, $userErrors) extends MockShopifyClient
        {
            /** @var array<int, array<string, mixed>> */
            public array $asked = [];

            public function __construct(protected ?array $cart, protected array $userErrors) {}

            public function query(string $queryPath, array $variables = []): array
            {
                if ($queryPath !== 'storefront/cart/preview_cart') {
                    return parent::query($queryPath, $variables);
                }
                $this->asked[] = $variables;
                if ($this->cart === null) {
                    throw new \RuntimeException('Shopify down');
                }

                return ['data' => ['cartCreate' => ['cart' => $this->userErrors ? null : $this->cart, 'userErrors' => $this->userErrors]]];
            }
        };
        $this->app->instance(StorefrontApiClientInterface::class, $client);
        $this->storefront = $client;

        return $client;
    }

    /**
     * What Shopify answers for one line of variant 91: a 4,000 INR unit, 241.21 off.
     *
     * @return array<string, mixed>
     */
    protected function quoteCart(string $discount = '241.21'): array
    {
        $allocations = (float) $discount > 0 ? [['discountedAmount' => ['amount' => $discount, 'currencyCode' => 'INR'], 'title' => 'Bundle offer']] : [];
        $total = number_format(4000 - (float) $discount, 2, '.', '');

        return [
            'id' => 'gid://shopify/Cart/q1',
            'lines' => ['edges' => [['node' => [
                'quantity' => 1,
                'merchandise' => ['id' => 'gid://shopify/ProductVariant/91'],
                'cost' => [
                    'totalAmount' => ['amount' => $total, 'currencyCode' => 'INR'],
                    'subtotalAmount' => ['amount' => '4000.0', 'currencyCode' => 'INR'],
                    'amountPerQuantity' => ['amount' => '4000.0', 'currencyCode' => 'INR'],
                ],
                'discountAllocations' => $allocations,
            ]]]],
            'cost' => ['subtotalAmount' => ['amount' => '4000.0', 'currencyCode' => 'INR'], 'totalAmount' => ['amount' => $total, 'currencyCode' => 'INR']],
        ];
    }

    /**
     * @param  array<int, array{variant_id: int|string, quantity: int}>  $lines
     */
    protected function quote(int $funnelId, array $lines, string $currency = 'INR'): TestResponse
    {
        $this->mock(ShopServiceInterface::class, fn ($mock) => $mock->shouldReceive('isCurrencySupported')->andReturn(true));
        Cache::put('currency_to_country_map', ['GBP' => 'GB', 'INR' => 'IN'], 3600);

        return $this->postJson('/api/v1/bundle-offers/quote', ['funnel_id' => $funnelId, 'lines' => $lines], ['X-Currency' => $currency]);
    }

    public function test_the_quote_is_what_shopify_prices_the_bundle_at_in_the_shoppers_market(): void
    {
        $funnel = $this->published(['all' => true]);
        $client = $this->quotingStorefront($this->quoteCart());

        $response = $this->quote($funnel->id, [['variant_id' => '91', 'quantity' => 1]]);

        $response->assertOk()
            ->assertJsonPath('data.currency', 'INR')
            ->assertJsonPath('data.subtotal', '4000.0')
            ->assertJsonPath('data.discount', '241.21')
            ->assertJsonPath('data.total', '3758.79')
            ->assertJsonPath('data.discount_applied', true)
            ->assertJsonPath('data.lines.0.variant_id', 91)
            ->assertJsonPath('data.lines.0.total', '3758.79')
            ->assertJsonPath('data.lines.0.discount_allocations.0.title', 'Bundle offer');

        $input = $client->asked[0];
        $this->assertSame('IN', $input['country']);
        $line = $input['input']['lines'][0];
        $this->assertSame('gid://shopify/ProductVariant/91', $line['merchandiseId']);
        $this->assertSame([['key' => '_zb_funnel', 'value' => (string) $funnel->id], ['key' => '_zb_placement', 'value' => 'mobile']], $line['attributes']);
    }

    public function test_a_bundle_shopify_does_not_discount_says_so(): void
    {
        $funnel = $this->published(['all' => true]);
        $this->quotingStorefront($this->quoteCart('0'));

        $this->quote($funnel->id, [['variant_id' => 'gid://shopify/ProductVariant/91', 'quantity' => 1]])
            ->assertOk()->assertJsonPath('data.discount_applied', false)->assertJsonPath('data.total', '4000.00');
    }

    public function test_the_same_variant_twice_is_one_line_with_the_summed_quantity(): void
    {
        $funnel = $this->published(['all' => true]);
        $client = $this->quotingStorefront($this->quoteCart());

        $this->quote($funnel->id, [['variant_id' => '91', 'quantity' => 1], ['variant_id' => '91', 'quantity' => 2]])->assertOk();

        $this->assertCount(1, $client->asked[0]['input']['lines']);
        $this->assertSame(3, $client->asked[0]['input']['lines'][0]['quantity']);
    }

    public function test_only_a_live_funnel_can_be_quoted(): void
    {
        $client = $this->quotingStorefront($this->quoteCart());
        $paused = $this->published(['all' => true]);
        $this->feed->unpublish($paused);
        $ended = $this->published(['all' => true]);
        FunnelFeedEntry::query()->where('funnel_id', $ended->id)->update(['live_until' => now()->subMinute()]);
        $notStarted = $this->published(['all' => true]);
        FunnelFeedEntry::query()->where('funnel_id', $notStarted->id)->update(['live_from' => now()->addHour()]);

        foreach ([$paused->id, $ended->id, $notStarted->id, 999999] as $id) {
            $this->quote($id, [['variant_id' => '91', 'quantity' => 1]])->assertNotFound();
        }
        $this->assertSame([], $client->asked);
    }

    public function test_a_variant_the_funnel_does_not_offer_is_refused_without_asking_shopify(): void
    {
        $funnel = $this->published(['all' => true]);
        $client = $this->quotingStorefront($this->quoteCart());

        $this->quote($funnel->id, [['variant_id' => '91', 'quantity' => 1], ['variant_id' => '12345', 'quantity' => 1]])
            ->assertStatus(422)->assertJsonPath('data.errors.lines.0', 'These variants are not part of this bundle offer: 12345');
        $this->assertSame([], $client->asked);
    }

    public function test_shopify_refusing_the_cart_is_a_422_and_a_shopify_failure_a_503(): void
    {
        $funnel = $this->published(['all' => true]);
        $this->quotingStorefront($this->quoteCart(), [['message' => 'The product is not available.']]);
        $this->quote($funnel->id, [['variant_id' => '91', 'quantity' => 1]])
            ->assertStatus(422)->assertJsonPath('data.errors.lines.0', 'The product is not available.');

        Cache::flush();
        $this->quotingStorefront(null);
        $this->quote($funnel->id, [['variant_id' => '91', 'quantity' => 1]])->assertStatus(503)->assertJsonPath('success', false);
    }

    public function test_the_same_quote_is_reused_until_the_funnel_changes(): void
    {
        $funnel = $this->published(['all' => true]);
        $client = $this->quotingStorefront($this->quoteCart());
        $lines = [['variant_id' => '91', 'quantity' => 1]];

        $this->quote($funnel->id, $lines)->assertOk();
        $this->quote($funnel->id, $lines)->assertOk();
        $this->assertCount(1, $client->asked);

        usleep(3000);
        $this->feed->touch();
        $this->quote($funnel->id, $lines)->assertOk();
        $this->assertCount(2, $client->asked);

        // Another market is another quote.
        Cache::put('currency_to_country_map', ['GBP' => 'GB', 'INR' => 'IN', 'USD' => 'US'], 3600);
        $this->quote($funnel->id, $lines, 'USD')->assertOk();
        $this->assertCount(3, $client->asked);
        $this->assertSame('US', $client->asked[2]['country']);
    }

    public function test_an_invalid_quote_request_is_a_422(): void
    {
        $funnel = $this->published(['all' => true]);
        $this->quotingStorefront($this->quoteCart());

        foreach ([
            [],
            ['funnel_id' => $funnel->id],
            ['funnel_id' => $funnel->id, 'lines' => []],
            ['funnel_id' => 0, 'lines' => [['variant_id' => '91', 'quantity' => 1]]],
            ['funnel_id' => $funnel->id, 'lines' => [['variant_id' => 'abc', 'quantity' => 1]]],
            ['funnel_id' => $funnel->id, 'lines' => [['variant_id' => '91', 'quantity' => 0]]],
            ['funnel_id' => $funnel->id, 'lines' => [['variant_id' => '91']]],
        ] as $body) {
            $this->postJson('/api/v1/bundle-offers/quote', $body)->assertStatus(422);
        }
    }

    public function test_invalid_requests_are_rejected(): void
    {
        $this->postJson('/api/v1/bundle-offers', [])->assertStatus(422);
        $this->postJson('/api/v1/bundle-offers', ['type' => 'product'])->assertStatus(422);
        $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => 'abc'])->assertStatus(422);
        $this->postJson('/api/v1/bundle-offers', ['type' => 'cart'])->assertStatus(422);
        $this->postJson('/api/v1/bundle-offers', ['type' => 'guard', 'cart_id' => 'x'])->assertStatus(422);
    }

    public function test_the_endpoint_is_rate_limited_per_address(): void
    {
        config(['bundles.feed.mobile_rate_limit_per_minute' => 2]);
        $this->published(['all' => true]);
        $this->mockProducts([$this->productNode(100)]);

        $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'])->assertOk();
        $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'])->assertOk();
        $this->postJson('/api/v1/bundle-offers', ['type' => 'product', 'product_id' => '100'])->assertStatus(429);
    }

    public function test_events_are_counted_and_invalid_ones_rejected(): void
    {
        $funnel = $this->published(['all' => true]);

        $this->postJson('/api/v1/bundle-offers/events', ['events' => [
            ['funnel_id' => $funnel->id, 'type' => 'impression'],
            ['funnel_id' => $funnel->id, 'type' => 'impression'],
            ['funnel_id' => $funnel->id, 'type' => 'accept'],
        ]])->assertOk()->assertJsonPath('data.recorded', 3);

        $stat = FunnelStat::query()->where('funnel_id', $funnel->id)->firstOrFail();
        $this->assertSame(2, (int) $stat->impressions);
        $this->assertSame(1, (int) $stat->accepts);

        $this->postJson('/api/v1/bundle-offers/events', ['events' => [['funnel_id' => $funnel->id, 'type' => 'hack']]])->assertStatus(422);
        $this->postJson('/api/v1/bundle-offers/events', ['events' => []])->assertStatus(422);
        $this->postJson('/api/v1/bundle-offers/events', [])->assertStatus(422);
    }

    public function test_a_cart_line_carries_its_attributes_cost_and_discount(): void
    {
        $line = CartLineItemDTO::fromShopifyResponse([
            'id' => 'gid://shopify/CartLine/1', 'quantity' => 2,
            'attributes' => [['key' => '_zb_funnel', 'value' => '5']],
            'merchandise' => ['id' => 'gid://shopify/ProductVariant/1', 'title' => 'V', 'price' => ['amount' => '20.00', 'currencyCode' => 'GBP'], 'product' => ['id' => 'gid://shopify/Product/1', 'title' => 'P']],
            'cost' => [
                'totalAmount' => ['amount' => '36.00', 'currencyCode' => 'GBP'], 'subtotalAmount' => ['amount' => '40.00', 'currencyCode' => 'GBP'],
                'amountPerQuantity' => ['amount' => '18.00', 'currencyCode' => 'GBP'], 'compareAtAmountPerQuantity' => null,
            ],
            'discountAllocations' => [['discountedAmount' => ['amount' => '4.00', 'currencyCode' => 'GBP'], 'title' => 'Bundle and save']],
        ]);

        $this->assertSame(['total' => '36.00', 'subtotal' => '40.00', 'unit' => '18.00', 'compare_at_unit' => null, 'currency' => 'GBP'], $line->cost);
        $this->assertSame([['title' => 'Bundle and save', 'code' => null, 'amount' => '4.00', 'currency' => 'GBP']], $line->discountAllocations);
        $this->assertSame('_zb_funnel', $line->attributes[0]['key']);
    }

    public function test_a_cart_line_without_cost_data_still_builds(): void
    {
        $line = CartLineItemDTO::fromShopifyResponse([
            'id' => 'gid://shopify/CartLine/1', 'quantity' => 1,
            'merchandise' => ['id' => 'gid://shopify/ProductVariant/1', 'title' => 'V', 'product' => ['id' => 'gid://shopify/Product/1', 'title' => 'P']],
        ]);

        $this->assertNull($line->cost);
        $this->assertSame([], $line->discountAllocations);
    }
}
