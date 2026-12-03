<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * The Function config must fit what the Shopify Function can read (ticket 09).
 */
class FunnelFunctionConfigSizeTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        // Fixed here so a limit set in a developer's .env does not change the tests.
        config(['bundles.discount_mode' => 'function', 'bundles.funnel.function_config_max_bytes' => 10000]);

        // Product 1 has variants 11 (S), 12 (M), 13 (L); product 2 has variant 21.
        $byId = collect([
            $this->variantNode(11, ['product' => 1, 'variant' => 'S', 'price' => '10.00']),
            $this->variantNode(12, ['product' => 1, 'variant' => 'M', 'price' => '30.00']),
            $this->variantNode(13, ['product' => 1, 'variant' => 'L', 'price' => '50.00']),
            $this->variantNode(21, ['product' => 2, 'price' => '20.00']),
        ])->keyBy('id');

        Http::fake(['*/admin/api/*/graphql.json' => function (Request $request) use ($byId) {
            $query = $request['query'] ?? '';

            return Http::response(['data' => match (true) {
                str_contains($query, 'nodes(ids') => ['nodes' => collect($request['variables']['ids'] ?? [])->map(fn ($id) => $byId->get($id))->all()],
                str_contains($query, 'currentAppInstallation') => ['currentAppInstallation' => ['id' => 'gid://shopify/AppInstallation/1']],
                str_contains($query, 'currencyCode') => ['shop' => ['currencyCode' => 'GBP']],
                str_contains($query, 'metafieldsSet') => ['metafieldsSet' => ['metafields' => [['id' => 'gid://shopify/Metafield/1']], 'userErrors' => []]],
                str_contains($query, 'discountAutomaticAppCreate') => ['discountAutomaticAppCreate' => ['automaticAppDiscount' => ['discountId' => 'gid://shopify/DiscountAutomaticApp/9'], 'userErrors' => []]],
                default => ['discountAutomaticDelete' => ['deletedAutomaticDiscountId' => 'x', 'userErrors' => []]],
            }]);
        }]);
    }

    protected function api(string $method, string $uri, array $body = [])
    {
        return $this->json($method, "/api/shopify-app{$uri}", $body, $this->sessionHeaders());
    }

    /**
     * @return array<string, mixed>
     */
    protected function body(string $mode = 'separate', string $discountType = 'percentage'): array
    {
        $item = fn (int $variant) => ['discount_type' => $discountType] + $this->offerItem($variant, 1);

        return [
            'name' => 'Crystal bundle',
            'status' => 'active',
            'trigger' => ['all' => true],
            'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['variant_selection' => $mode],
            'items' => [$item(11), $item(12), $item(13), $item(21)],
        ];
    }

    protected function sent(string $needle): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', $needle))->count();
    }

    protected function legacyFunnel(): Funnel
    {
        $funnel = Funnel::create([
            'shop_domain' => self::SHOP, 'name' => 'Legacy', 'status' => Funnel::ACTIVE,
            'trigger' => ['all' => true], 'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['variant_selection' => 'separate'], 'design' => [], 'translations' => [],
            'discount_ids' => ['gid://shopify/DiscountAutomaticApp/5'],
        ]);
        foreach ([[1, 11], [1, 12], [1, 13], [2, 21]] as $position => [$product, $variant]) {
            $funnel->items()->create([
                'product_id' => "gid://shopify/Product/{$product}", 'variant_id' => self::variantId($variant), 'product_title' => "Product {$product}",
                'variant_title' => 'Default Title', 'price' => 10, 'quantity' => 1,
                'discount_type' => 'percentage', 'discount_value' => 10, 'position' => $position,
            ]);
        }

        return $funnel;
    }

    public function test_the_shipped_default_limit_is_ten_thousand_bytes(): void
    {
        $this->assertStringContainsString('BUNDLE_FUNNEL_FUNCTION_CONFIG_MAX_BYTES=10000', file_get_contents(base_path('.env.example')));
        $this->assertStringContainsString("env('BUNDLE_FUNNEL_FUNCTION_CONFIG_MAX_BYTES', 10000)", file_get_contents(config_path('bundles.php')));
    }

    public function test_a_funnel_under_the_limit_saves(): void
    {
        $this->api('POST', '/funnels', $this->body())->assertOk();

        $this->assertSame(1, Funnel::count());
    }

    public function test_a_funnel_over_the_limit_is_refused_with_a_clear_message(): void
    {
        config(['bundles.funnel.function_config_max_bytes' => 800]);

        $response = $this->api('POST', '/funnels', $this->body())->assertStatus(422);

        $this->assertStringContainsString('too big for the bundle discount to read', json_encode($response->json()));
        $this->assertStringContainsString('the limit is 800', json_encode($response->json()));
        $this->assertStringContainsString('Remove some variants or products', json_encode($response->json()));
        $this->assertSame(0, Funnel::count());
        $this->assertSame(0, $this->sent('discountAutomaticAppCreate'));
    }

    public function test_the_limit_comes_from_the_config(): void
    {
        config(['bundles.funnel.function_config_max_bytes' => 800]);
        $this->api('POST', '/funnels', $this->body())->assertStatus(422);

        config(['bundles.funnel.function_config_max_bytes' => 20000]);
        $this->api('POST', '/funnels', $this->body())->assertOk();
    }

    public function test_the_native_discount_mode_has_no_function_config_to_check(): void
    {
        config(['bundles.discount_mode' => 'native', 'bundles.funnel.function_config_max_bytes' => 50]);

        $this->api('POST', '/funnels', $this->body())->assertOk();
    }

    public function test_a_funnel_without_any_discount_publishes_no_function_config_and_is_not_checked(): void
    {
        config(['bundles.funnel.function_config_max_bytes' => 50]);

        $this->api('POST', '/funnels', $this->body('separate', 'none'))->assertOk();

        $this->assertSame(0, $this->sent('discountAutomaticAppCreate'));
    }

    public function test_draft_saves_are_not_checked(): void
    {
        config(['bundles.funnel.function_config_max_bytes' => 50]);

        $id = $this->api('POST', '/funnels/draft', ['name' => 'Draft', 'trigger' => ['all' => true]])->assertOk()->json('data.id');
        $this->api('PUT', "/funnels/{$id}/draft", ['items' => $this->body()['items']])->assertOk();
    }

    public function test_the_preview_reports_the_size_and_the_limit(): void
    {
        $body = $this->body();
        $preview = $this->api('POST', '/funnels/preview', ['items' => $body['items'], 'trigger' => $body['trigger'], 'placements' => $body['placements'], 'settings' => $body['settings']])
            ->assertOk()
            ->assertJsonPath('function_config_max_bytes', 10000)
            ->assertJsonPath('errors', []);

        $this->assertGreaterThan(500, $preview->json('function_config_bytes'));
        $this->assertLessThan(10000, $preview->json('function_config_bytes'));
    }

    public function test_the_preview_error_and_size_agree_when_the_limit_is_too_small(): void
    {
        config(['bundles.funnel.function_config_max_bytes' => 800]);
        $body = $this->body();

        $this->api('POST', '/funnels/preview', ['items' => $body['items'], 'trigger' => $body['trigger'], 'placements' => $body['placements'], 'settings' => $body['settings']])
            ->assertOk()
            ->assertJsonPath('function_config_max_bytes', 800)
            ->assertJson(fn ($json) => $json->where('function_config_bytes', fn ($bytes) => $bytes > 800)->etc());
    }

    public function test_the_preview_has_no_size_in_the_native_mode_or_without_discounts(): void
    {
        $body = $this->body('separate', 'none');
        $this->api('POST', '/funnels/preview', ['items' => $body['items'], 'trigger' => $body['trigger'], 'placements' => $body['placements'], 'settings' => $body['settings']])
            ->assertOk()
            ->assertJsonPath('function_config_bytes', null);

        config(['bundles.discount_mode' => 'native']);
        $body = $this->body();
        $this->api('POST', '/funnels/preview', ['items' => $body['items'], 'trigger' => $body['trigger'], 'placements' => $body['placements'], 'settings' => $body['settings']])
            ->assertOk()
            ->assertJsonPath('function_config_bytes', null);
    }

    public function test_the_size_reported_is_what_is_published_give_or_take_the_funnel_id(): void
    {
        $body = $this->body('dropdown');
        $preview = $this->api('POST', '/funnels/preview', ['items' => $body['items'], 'trigger' => $body['trigger'], 'placements' => $body['placements'], 'settings' => $body['settings']])
            ->assertOk();
        $this->api('POST', '/funnels', $body)->assertOk();

        $published = Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'discountAutomaticAppCreate'))->last()[0]['variables']['discount']['metafields'][0]['value'];

        // The estimate assumes an 8-digit funnel id, so it is never smaller than the real thing.
        $difference = $preview->json('function_config_bytes') - strlen($published);
        $this->assertGreaterThanOrEqual(0, $difference);
        $this->assertLessThan(12, $difference);
    }

    public function test_a_legacy_oversize_funnel_fails_the_sync_and_keeps_its_live_discount(): void
    {
        $funnel = $this->legacyFunnel();
        config(['bundles.funnel.function_config_max_bytes' => 800]);

        $this->artisan('funnels:resync')
            ->expectsOutputToContain('over the 800 byte limit')
            ->assertFailed();

        $this->assertSame(0, $this->sent('discountAutomaticAppCreate'));
        $this->assertSame(0, $this->sent('discountAutomaticDelete'));
        $this->assertSame(['gid://shopify/DiscountAutomaticApp/5'], $funnel->fresh()->discount_ids);
    }

    public function test_a_legacy_funnel_within_the_limit_still_resyncs(): void
    {
        $this->legacyFunnel();

        $this->artisan('funnels:resync')->assertSuccessful();

        $this->assertSame(1, $this->sent('discountAutomaticAppCreate'));
    }
}
