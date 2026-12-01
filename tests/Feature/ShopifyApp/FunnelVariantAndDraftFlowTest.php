<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Bundles\BundleMapPrice;
use App\Models\Funnels\Funnel;
use App\Services\Funnels\FunnelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * Scenarios across the three changes: variant identity, draft funnels and draft/unlisted products.
 */
class FunnelVariantAndDraftFlowTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
    }

    protected function api(string $method, string $uri, array $body = [])
    {
        return $this->json($method, "/api/shopify-app{$uri}", $body, $this->sessionHeaders());
    }

    public function test_a_sku_less_draft_product_goes_from_draft_saves_to_a_live_funnel(): void
    {
        $this->fakeCatalog([
            $this->variantNode(1, ['sku' => null, 'status' => 'DRAFT', 'channels' => []]),
            $this->variantNode(2, ['status' => 'UNLISTED']),
        ]);

        // Next on step 1, 2 and 3.
        $id = $this->api('POST', '/funnels/draft', ['name' => 'Summer', 'trigger' => ['all' => true], 'draft_step' => 2])
            ->assertOk()->json('data.id');
        $this->api('PUT', "/funnels/{$id}/draft", ['items' => [$this->offerItem(1), $this->offerItem(2)], 'draft_step' => 3])
            ->assertOk()
            ->assertJsonPath('data.items.0.sku', null);
        $this->api('PUT', "/funnels/{$id}/draft", ['translations' => ['title' => 'Bundle & save'], 'draft_step' => 3])
            ->assertOk()
            ->assertJsonPath('data.draft_step', 3)
            ->assertJsonPath('data.published', false);

        // Reopen: the draft comes back complete.
        $this->api('GET', "/funnels/{$id}")->assertOk()->assertJsonPath('data.draft_step', 3)->assertJsonCount(2, 'data.items');

        // Final Save and go live: warnings, no errors.
        $this->partialMock(FunnelSyncService::class)->shouldReceive('sync')->once();
        $response = $this->api('PUT', "/funnels/{$id}", $this->funnelInput([$this->offerItem(1), $this->offerItem(2)]) + ['name' => 'Summer', 'status' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.published', true)
            ->assertJsonPath('data.draft_step', null);

        $warnings = collect($response->json('warnings'));
        $this->assertTrue($warnings->contains(fn ($w) => str_contains($w, 'has no SKU')));
        $this->assertTrue($warnings->contains(fn ($w) => str_contains($w, 'draft product')));
        $this->assertFalse($warnings->contains(fn ($w) => str_contains($w, 'UNLISTED')));
        $this->assertNotNull(Funnel::find($id)->published_at);
    }

    public function test_the_draft_endpoints_do_not_change_a_published_funnel(): void
    {
        $this->fakeCatalog([$this->variantNode(1), $this->variantNode(2)]);
        $id = $this->api('POST', '/funnels/draft', ['name' => 'Live', 'items' => [$this->offerItem(1), $this->offerItem(2)]])->json('data.id');
        Funnel::whereKey($id)->update(['published_at' => now(), 'status' => 'active']);

        $this->api('PUT', "/funnels/{$id}/draft", ['name' => 'Hijacked', 'items' => [$this->offerItem(1)]])->assertStatus(422);

        $funnel = Funnel::with('items')->find($id);
        $this->assertSame('Live', $funnel->name);
        $this->assertCount(2, $funnel->items);
    }

    public function test_a_map_row_for_a_sku_less_variant_is_enforced_in_a_funnel(): void
    {
        $this->fakeCatalog([$this->variantNode(1, ['sku' => null]), $this->variantNode(2)]);
        BundleMapPrice::create(['variant_id' => self::variantId(1), 'sku' => null, 'map_price' => 19]);

        $this->api('POST', '/funnels/preview', $this->funnelInput([$this->offerItem(1), $this->offerItem(2)]))
            ->assertOk()
            ->assertJsonPath('errors.0', 'Product 1: the discounted price 18.00 is below its MAP of 19.00.');
    }

    public function test_a_legacy_sku_only_map_row_enforces_before_and_after_the_backfill(): void
    {
        $this->fakeCatalog([$this->variantNode(1, ['sku' => 'AB1']), $this->variantNode(2)]);
        BundleMapPrice::create(['sku' => 'AB1', 'map_price' => 19]);
        $expected = 'Product 1: the discounted price 18.00 is below its MAP of 19.00.';
        $input = $this->funnelInput([$this->offerItem(1), $this->offerItem(2)]);

        $this->api('POST', '/funnels/preview', $input)->assertJsonPath('errors.0', $expected);

        $this->artisan('bundles:backfill-map-variants')->assertSuccessful();
        $this->assertDatabaseHas('bundle_map_prices', ['sku' => 'AB1', 'variant_id' => self::variantId(1)]);

        $this->api('POST', '/funnels/preview', $input)->assertJsonPath('errors.0', $expected);
    }
}
