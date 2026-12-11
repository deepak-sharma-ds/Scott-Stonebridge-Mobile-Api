<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use App\Services\Funnels\VariantRuleBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * The shared bundle discount mode limits the size of each variant's rule list (ADR 0032, ticket 03).
 */
class FunnelVariantRuleBudgetTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        // Fixed here so limits set in a developer's .env do not change the tests.
        config([
            'bundles.discount_mode' => 'shared',
            'bundles.funnel.function_config_max_bytes' => 10000,
            'bundles.funnel.variant_rules_max_bytes' => 4000,
        ]);

        $byId = collect([
            $this->variantNode(11, ['product' => 1, 'variant' => 'S', 'price' => '10.00']),
            $this->variantNode(12, ['product' => 1, 'variant' => 'M', 'price' => '30.00']),
            $this->variantNode(13, ['product' => 1, 'variant' => 'L', 'price' => '50.00']),
            $this->variantNode(21, ['product' => 2, 'price' => '20.00']),
        ])->keyBy('id');

        Http::fake(['*/admin/api/*/graphql.json' => function (Request $request) use ($byId) {
            $query = $request['query'] ?? '';

            return Http::response(['data' => match (true) {
                str_contains($query, 'discountNodesCount') => ['discountNodesCount' => ['count' => 0]],
                str_contains($query, 'discountNode(') => ['discountNode' => ['id' => 'gid://shopify/DiscountAutomaticNode/9', 'discount' => ['status' => 'ACTIVE']]],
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
    protected function body(string $status = 'active', string $discountType = 'percentage'): array
    {
        $item = fn (int $variant) => ['discount_type' => $discountType] + $this->offerItem($variant, 1);

        return [
            'name' => 'Crystal bundle',
            'status' => $status,
            'trigger' => ['all' => true],
            'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['variant_selection' => 'separate'],
            'items' => [$item(11), $item(12), $item(13), $item(21)],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    protected function previewOf(array $body): array
    {
        return $this->api('POST', '/funnels/preview', ['items' => $body['items'], 'trigger' => $body['trigger'], 'placements' => $body['placements'], 'settings' => $body['settings']])
            ->assertOk()
            ->json();
    }

    /**
     * Another active funnel that shares variants 11 and 21 with the body above.
     */
    protected function storedFunnel(string $status = Funnel::ACTIVE): Funnel
    {
        $funnel = Funnel::create([
            'shop_domain' => self::SHOP, 'name' => 'Stored', 'status' => $status,
            'trigger' => ['all' => true], 'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['variant_selection' => 'separate'], 'design' => [], 'translations' => [],
        ]);
        foreach ([[1, 11], [2, 21]] as $position => [$product, $variant]) {
            $funnel->items()->create([
                'product_id' => "gid://shopify/Product/{$product}", 'variant_id' => self::variantId($variant), 'product_title' => "Product {$product}",
                'variant_title' => 'Default Title', 'price' => 10, 'quantity' => 1,
                'discount_type' => 'percentage', 'discount_value' => 10, 'position' => $position,
            ]);
        }

        return $funnel;
    }

    public function test_a_funnel_whose_variants_fit_the_budget_saves(): void
    {
        $this->api('POST', '/funnels', $this->body())->assertOk();

        $this->assertSame(1, Funnel::count());
    }

    public function test_an_active_funnel_over_the_budget_is_refused_with_a_clear_message(): void
    {
        config(['bundles.funnel.variant_rules_max_bytes' => 100]);

        $response = $this->api('POST', '/funnels', $this->body())->assertStatus(422);

        $text = json_encode($response->json());
        $this->assertStringContainsString('would be in 1 active funnels', $text);
        $this->assertStringContainsString('the limit is 100', $text);
        $this->assertStringContainsString('Pause another funnel that uses it or remove it from this one', $text);
        $this->assertStringContainsString('Product 1 (S)', str_replace('\\/', '/', $text));
        $this->assertSame(0, Funnel::count());
    }

    public function test_the_limit_is_exact(): void
    {
        $bytes = $this->previewOf($this->body())['function_config_bytes'];

        config(['bundles.funnel.variant_rules_max_bytes' => $bytes]);
        $this->api('POST', '/funnels', $this->body())->assertOk();

        config(['bundles.funnel.variant_rules_max_bytes' => $bytes - 1]);
        $this->api('POST', '/funnels', $this->body())->assertStatus(422);
        $this->assertSame(1, Funnel::count());
    }

    public function test_funnels_sharing_a_variant_add_to_its_list(): void
    {
        $alone = $this->previewOf($this->body())['function_config_bytes'];
        $this->storedFunnel();
        $this->storedFunnel();

        $shared = $this->previewOf($this->body())['function_config_bytes'];
        $this->assertGreaterThan($alone, $shared);

        config(['bundles.funnel.variant_rules_max_bytes' => $shared - 1]);
        $response = $this->api('POST', '/funnels', $this->body())->assertStatus(422);

        $this->assertStringContainsString('would be in 3 active funnels', json_encode($response->json()));
    }

    public function test_paused_funnels_do_not_count(): void
    {
        $alone = $this->previewOf($this->body())['function_config_bytes'];
        $this->storedFunnel(Funnel::INACTIVE);

        $this->assertSame($alone, $this->previewOf($this->body())['function_config_bytes']);
    }

    public function test_a_paused_or_draft_save_is_not_checked(): void
    {
        config(['bundles.funnel.variant_rules_max_bytes' => 100]);

        $this->api('POST', '/funnels', $this->body('inactive'))->assertOk();

        $id = $this->api('POST', '/funnels/draft', ['name' => 'Draft', 'trigger' => ['all' => true]])->assertOk()->json('data.id');
        $this->api('PUT', "/funnels/{$id}/draft", ['items' => $this->body()['items']])->assertOk();
    }

    public function test_resuming_a_funnel_is_checked(): void
    {
        $id = $this->api('POST', '/funnels', $this->body('inactive'))->assertOk()->json('data.id');
        config(['bundles.funnel.variant_rules_max_bytes' => 100]);

        $this->api('POST', "/funnels/{$id}/status", ['status' => 'active'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This funnel needs changes before it can be resumed.');

        $this->assertSame(Funnel::INACTIVE, Funnel::find($id)->status);
    }

    public function test_a_funnel_that_fits_passes_the_check_when_resumed(): void
    {
        $id = $this->api('POST', '/funnels', $this->body('inactive'))->assertOk()->json('data.id');

        $this->api('POST', "/funnels/{$id}/status", ['status' => 'active'])->assertOk();

        $this->assertSame(Funnel::ACTIVE, Funnel::find($id)->status);
        $this->assertSame(0, Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'discountAutomaticDelete'))->count());
    }

    public function test_updating_an_active_funnel_does_not_count_its_stored_version_twice(): void
    {
        $id = $this->api('POST', '/funnels', $this->body())->assertOk()->json('data.id');
        $builder = app(VariantRuleBuilder::class);
        $stored = collect([11, 12, 13, 21])->map(fn ($n) => strlen($builder->encode($builder->forVariant(self::variantId($n)))))->max();

        config(['bundles.funnel.variant_rules_max_bytes' => $stored]);

        $this->api('PUT', "/funnels/{$id}", $this->body())->assertOk();
    }

    public function test_the_preview_reports_the_largest_variant_and_the_budget_without_blocking(): void
    {
        config(['bundles.funnel.variant_rules_max_bytes' => 100]);

        $preview = $this->previewOf($this->body());

        $this->assertSame(100, $preview['function_config_max_bytes']);
        $this->assertGreaterThan(100, $preview['function_config_bytes']);
        $this->assertSame([], $preview['errors']);
    }

    public function test_the_budget_never_exceeds_what_shopify_passes_on(): void
    {
        config(['bundles.funnel.variant_rules_max_bytes' => 50000]);

        $this->assertSame(10000, $this->previewOf($this->body())['function_config_max_bytes']);
    }

    public function test_a_funnel_without_any_discount_has_no_rules_and_is_not_checked(): void
    {
        config(['bundles.funnel.variant_rules_max_bytes' => 50]);

        $this->assertNull($this->previewOf($this->body('active', 'none'))['function_config_bytes']);
        $this->api('POST', '/funnels', $this->body('active', 'none'))->assertOk();
    }

    public function test_the_function_mode_is_unchanged(): void
    {
        config(['bundles.discount_mode' => 'function', 'bundles.funnel.variant_rules_max_bytes' => 50]);

        $preview = $this->previewOf($this->body());

        $this->assertSame(10000, $preview['function_config_max_bytes']);
        $this->api('POST', '/funnels', $this->body())->assertOk();
        $this->assertSame(1, Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'discountAutomaticAppCreate'))->count());
    }

    public function test_the_shared_mode_offers_the_variant_dropdown(): void
    {
        $this->api('GET', '/funnels/defaults')->assertOk()->assertJsonPath('capabilities.variant_dropdown', true);
    }
}
