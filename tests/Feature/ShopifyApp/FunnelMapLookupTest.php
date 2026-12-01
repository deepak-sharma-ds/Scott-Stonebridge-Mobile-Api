<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Bundles\BundleMapPrice;
use App\Services\Bundles\MapPriceLookup;
use App\Services\Funnels\FunnelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

class FunnelMapLookupTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
    }

    protected function variant(int $n, ?string $sku): array
    {
        return ['variant_id' => self::variantId($n), 'sku' => $sku];
    }

    public function test_variant_row_wins_over_a_sku_row(): void
    {
        BundleMapPrice::create(['sku' => 'A1', 'map_price' => 50]);
        BundleMapPrice::create(['variant_id' => self::variantId(1), 'sku' => 'A1', 'map_price' => 10]);

        $result = app(MapPriceLookup::class)->forVariants([$this->variant(1, 'A1')]);

        $this->assertSame(['map_price' => 10.0, 'source' => 'variant'], $result[self::variantId(1)]);
    }

    public function test_sku_row_is_the_fallback_when_no_variant_row_exists(): void
    {
        BundleMapPrice::create(['sku' => 'A1', 'map_price' => 50]);

        $result = app(MapPriceLookup::class)->forVariants([$this->variant(1, 'A1')]);

        $this->assertSame(['map_price' => 50.0, 'source' => 'sku'], $result[self::variantId(1)]);
    }

    public function test_sku_lookup_ignores_case_and_a_variant_without_any_match_is_absent(): void
    {
        BundleMapPrice::create(['sku' => 'abc', 'map_price' => 5]);

        $result = app(MapPriceLookup::class)->forVariants([$this->variant(1, 'ABC'), $this->variant(2, 'ZZZ'), $this->variant(3, null)]);

        $this->assertSame(5.0, $result[self::variantId(1)]['map_price']);
        $this->assertArrayNotHasKey(self::variantId(2), $result);
        $this->assertArrayNotHasKey(self::variantId(3), $result);
    }

    public function test_a_sku_less_variant_can_have_a_variant_row(): void
    {
        BundleMapPrice::create(['variant_id' => self::variantId(7), 'sku' => null, 'map_price' => 12]);

        $result = app(MapPriceLookup::class)->forVariants([$this->variant(7, null)]);

        $this->assertSame(12.0, $result[self::variantId(7)]['map_price']);
    }

    public function test_a_variant_row_is_not_used_for_another_variant_sharing_its_sku(): void
    {
        BundleMapPrice::create(['variant_id' => self::variantId(1), 'sku' => 'SHARED', 'map_price' => 10]);

        $result = app(MapPriceLookup::class)->forVariants([$this->variant(1, 'SHARED'), $this->variant(2, 'SHARED')]);

        $this->assertArrayHasKey(self::variantId(1), $result);
        $this->assertArrayNotHasKey(self::variantId(2), $result);
    }

    public function test_a_sku_row_applies_to_every_variant_sharing_the_sku(): void
    {
        BundleMapPrice::create(['sku' => 'SHARED', 'map_price' => 30]);

        $result = app(MapPriceLookup::class)->forVariants([$this->variant(1, 'SHARED'), $this->variant(2, 'SHARED')]);

        $this->assertSame(30.0, $result[self::variantId(1)]['map_price']);
        $this->assertSame(30.0, $result[self::variantId(2)]['map_price']);
    }

    public function test_funnel_validation_blocks_a_discount_below_the_sku_map(): void
    {
        $this->fakeCatalog([$this->variantNode(1, ['sku' => 'A1', 'price' => '20.00']), $this->variantNode(2, ['sku' => 'A2', 'price' => '20.00'])]);
        BundleMapPrice::create(['sku' => 'A1', 'map_price' => 19]);

        $prepared = app(FunnelService::class)->prepare($this->funnelInput([$this->offerItem(1), $this->offerItem(2)]));

        $this->assertContains('Product 1: the discounted price 18.00 is below its MAP of 19.00.', $prepared['errors']);
    }

    public function test_funnel_validation_uses_the_variant_map_over_the_sku_map(): void
    {
        $this->fakeCatalog([$this->variantNode(1, ['sku' => 'A1']), $this->variantNode(2, ['sku' => 'A2'])]);
        BundleMapPrice::create(['sku' => 'A1', 'map_price' => 19]);
        BundleMapPrice::create(['variant_id' => self::variantId(1), 'sku' => 'A1', 'map_price' => 10]);

        $prepared = app(FunnelService::class)->prepare($this->funnelInput([$this->offerItem(1), $this->offerItem(2)]));

        $this->assertSame([], $prepared['errors']);
    }

    public function test_funnel_validation_checks_map_of_a_sku_less_variant_by_its_variant_row(): void
    {
        $this->fakeCatalog([$this->variantNode(1, ['sku' => null]), $this->variantNode(2, ['sku' => 'A2'])]);
        BundleMapPrice::create(['variant_id' => self::variantId(1), 'sku' => null, 'map_price' => 19]);

        $prepared = app(FunnelService::class)->prepare($this->funnelInput([$this->offerItem(1), $this->offerItem(2)]));

        $this->assertContains('Product 1: the discounted price 18.00 is below its MAP of 19.00.', $prepared['errors']);
    }

    public function test_map_below_enforcement_is_only_a_warning_when_enforce_is_off(): void
    {
        config(['bundles.map.enforce' => false]);
        $this->fakeCatalog([$this->variantNode(1, ['sku' => 'A1']), $this->variantNode(2, ['sku' => 'A2'])]);
        BundleMapPrice::create(['sku' => 'A1', 'map_price' => 19]);

        $prepared = app(FunnelService::class)->prepare($this->funnelInput([$this->offerItem(1), $this->offerItem(2)]));

        $this->assertSame([], $prepared['errors']);
        $this->assertContains('Product 1: the discounted price 18.00 is below its MAP of 19.00.', $prepared['warnings']);
    }

    public function test_missing_map_still_warns_for_a_variant_with_a_sku(): void
    {
        $this->fakeCatalog([$this->variantNode(1, ['sku' => 'A1']), $this->variantNode(2, ['sku' => 'A2'])]);

        $prepared = app(FunnelService::class)->prepare($this->funnelInput([$this->offerItem(1), $this->offerItem(2)]));

        $this->assertContains('Product 1: no MAP price on file for SKU A1.', $prepared['warnings']);
    }
}
