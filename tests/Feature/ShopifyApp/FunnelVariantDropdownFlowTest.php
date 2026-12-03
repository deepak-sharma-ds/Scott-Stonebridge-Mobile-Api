<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use App\Services\Funnels\FunnelDefaults;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * The whole variant dropdown flow through the API, the sync and the backfill (ADR 0031, ticket 07).
 */
class FunnelVariantDropdownFlowTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        config(['bundles.discount_mode' => 'function']);

        // Product 1 has variants 11 (S), 12 (M), 13 (L); product 2 has variant 21.
        $this->fakeShopify([
            $this->variantNode(11, ['product' => 1, 'variant' => 'S', 'price' => '10.00']),
            $this->variantNode(12, ['product' => 1, 'variant' => 'M', 'price' => '30.00']),
            $this->variantNode(13, ['product' => 1, 'variant' => 'L', 'price' => '50.00']),
            $this->variantNode(21, ['product' => 2, 'price' => '20.00']),
        ]);
    }

    /**
     * Fakes the catalog lookups and everything the sync calls, so a funnel can really go live.
     *
     * @param  array<int, array>  $nodes
     */
    protected function fakeShopify(array $nodes): void
    {
        $byId = collect($nodes)->keyBy('id');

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
    protected function lastPublishedConfig(): array
    {
        $requests = Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsSet'));
        $this->assertNotEmpty($requests, 'No storefront config was published.');

        return json_decode($requests->last()[0]['variables']['metafields'][0]['value'], true);
    }

    /**
     * @return array<string, mixed>
     */
    protected function lastFunctionConfig(): array
    {
        $requests = Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'discountAutomaticAppCreate'));
        $this->assertNotEmpty($requests, 'No bundle discount was created.');

        return json_decode($requests->last()[0]['variables']['discount']['metafields'][0]['value'], true);
    }

    /**
     * Full save body: product 1 with S, M (default) and L, plus product 2, in an interleaved order.
     *
     * @return array<string, mixed>
     */
    protected function saveBody(string $mode, string $status = 'active'): array
    {
        return [
            'name' => 'Crystal bundle',
            'status' => $status,
            'trigger' => ['all' => true],
            'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['variant_selection' => $mode],
            'items' => [
                $this->offerItem(11, 1),
                $this->offerItem(21, 1),
                $this->offerItem(12, 1) + ['is_default' => true],
                $this->offerItem(13, 1),
            ],
        ];
    }

    public function test_a_dropdown_funnel_goes_from_draft_saves_to_live_and_switches_modes_without_losing_anything(): void
    {
        // Step 1 (Trigger), step 2 (Offer) and step 3 (Summary) each save a draft.
        $id = $this->api('POST', '/funnels/draft', ['name' => 'Crystal bundle', 'trigger' => ['all' => true], 'settings' => ['variant_selection' => 'dropdown'], 'draft_step' => 1])
            ->assertOk()->json('data.id');

        $this->api('PUT', "/funnels/{$id}/draft", ['items' => $this->saveBody('dropdown')['items'], 'draft_step' => 2])
            ->assertOk()
            ->assertJsonPath('data.published', false)
            ->assertJsonCount(2, 'data.offer_products')
            ->assertJsonPath('data.offer_products.0.variants', [self::variantId(11), self::variantId(12), self::variantId(13)])
            ->assertJsonPath('data.offer_products.0.default_variant_id', self::variantId(12));

        $this->api('PUT', "/funnels/{$id}/draft", ['placements' => $this->saveBody('dropdown')['placements'], 'draft_step' => 3])->assertOk();
        Http::assertNotSent(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsSet'));

        // Save and go live.
        $this->api('PUT', "/funnels/{$id}", $this->saveBody('dropdown'))
            ->assertOk()
            ->assertJsonPath('message', 'Funnel saved and live.')
            ->assertJsonPath('data.published', true)
            ->assertJsonPath('data.items_count', 2);

        $this->assertSame([11, 12, 13, 21], Funnel::findOrFail($id)->items->map(fn ($i) => (int) basename($i->variant_id))->all());

        $config = $this->lastPublishedConfig();
        $this->assertSame(2, $config['v']);
        $this->assertSame('dropdown', $config['funnels'][0]['settings']['variant_selection']);
        $this->assertSame([[11, 12, 13], [21]], array_map(fn ($p) => array_column($p['variants'], 'variant_id'), $config['funnels'][0]['offer_products']));
        $this->assertSame([12, 21], array_column($config['funnels'][0]['offer_products'], 'default_variant_id'));

        $function = $this->lastFunctionConfig();
        $this->assertSame('dropdown', $function['mode']);
        $this->assertCount(2, $function['offer_products']);
        $this->assertCount(4, $function['items']);

        // Switch to separate lines: one single-variant product per variant, nothing lost.
        $this->api('PUT', "/funnels/{$id}", $this->saveBody('separate'))
            ->assertOk()
            ->assertJsonCount(4, 'data.offer_products')
            ->assertJsonPath('data.items_count', 4);
        $this->assertSame('separate', $this->lastFunctionConfig()['mode']);
        $this->assertCount(4, $this->lastPublishedConfig()['funnels'][0]['offer_products']);

        // And back to the dropdown: regrouped, the default is kept.
        $this->api('PUT', "/funnels/{$id}", $this->saveBody('dropdown'))
            ->assertOk()
            ->assertJsonCount(2, 'data.offer_products')
            ->assertJsonPath('data.offer_products.0.default_variant_id', self::variantId(12));
        $this->assertSame('dropdown', $this->lastFunctionConfig()['mode']);
    }

    public function test_a_published_funnel_is_not_changed_by_the_draft_endpoints(): void
    {
        $id = $this->api('POST', '/funnels', $this->saveBody('dropdown'))->assertOk()->json('data.id');

        $this->api('PUT', "/funnels/{$id}/draft", ['items' => [$this->offerItem(21, 1)]])->assertStatus(422);

        $this->assertCount(4, Funnel::findOrFail($id)->items);
    }

    public function test_a_dropdown_funnel_with_only_one_product_cannot_be_saved(): void
    {
        $body = $this->saveBody('dropdown');
        $body['items'] = [$this->offerItem(11, 1), $this->offerItem(12, 1) + ['is_default' => true]];

        $this->api('POST', '/funnels', $body)
            ->assertStatus(422)
            ->assertJsonFragment(['A bundle needs at least 2 different products. Variants of the same product count once.']);
    }

    public function test_a_funnel_that_existed_before_the_dropdown_keeps_its_lines_after_the_backfill_and_resync(): void
    {
        // New funnels would default to the dropdown, but this one was saved before the setting existed.
        config(['bundles.funnel.variant_selection' => 'dropdown']);
        $funnel = Funnel::create([
            'shop_domain' => self::SHOP, 'name' => 'Legacy', 'status' => Funnel::ACTIVE,
            'trigger' => ['all' => true], 'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['popup_delay' => 0], 'design' => [], 'translations' => [],
        ]);
        foreach ([[1, 11, 'S'], [1, 12, 'M'], [2, 21, null]] as $position => [$product, $variant, $title]) {
            $funnel->items()->create([
                'product_id' => "gid://shopify/Product/{$product}", 'variant_id' => self::variantId($variant), 'product_title' => "Product {$product}",
                'variant_title' => $title ?? 'Default Title', 'price' => 10, 'quantity' => 1,
                'discount_type' => 'percentage', 'discount_value' => 10, 'position' => $position,
            ]);
        }

        $this->artisan('funnels:backfill-variant-selection')->assertSuccessful();

        $this->assertSame('separate', $funnel->fresh()->settings['variant_selection']);
        $config = $this->lastPublishedConfig();
        $this->assertSame(2, $config['v']);
        $this->assertSame('separate', $config['funnels'][0]['settings']['variant_selection']);
        $this->assertCount(3, $config['funnels'][0]['offer_products']);
        $this->assertCount(3, $config['funnels'][0]['items']);
        $this->assertSame('separate', $this->lastFunctionConfig()['mode']);
        $this->assertSame('dropdown', FunnelDefaults::variantSelection());
    }
}
