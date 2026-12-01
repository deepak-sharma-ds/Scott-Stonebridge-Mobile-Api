<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Bundles\BundleMapPrice;
use App\Services\Funnels\FunnelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

class FunnelSkuLessVariantTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
    }

    protected function prepare(array $items): array
    {
        return app(FunnelService::class)->prepare($this->funnelInput($items));
    }

    public function test_a_sku_less_variant_is_a_warning_not_an_error(): void
    {
        $this->fakeCatalog([$this->variantNode(1, ['sku' => null]), $this->variantNode(2)]);

        $prepared = $this->prepare([$this->offerItem(1), $this->offerItem(2)]);

        $this->assertSame([], array_values(array_filter($prepared['errors'], fn ($e) => str_contains($e, 'no SKU'))));
        $this->assertTrue(collect($prepared['warnings'])->contains(fn ($w) => str_contains($w, 'Product 1 has no SKU')));
        $this->assertNull($prepared['items'][0]['sku']);
    }

    public function test_sku_less_variant_without_a_map_row_warns_by_label(): void
    {
        $this->fakeCatalog([$this->variantNode(1, ['sku' => null]), $this->variantNode(2)]);

        $prepared = $this->prepare([$this->offerItem(1), $this->offerItem(2)]);

        $this->assertContains('Product 1: no MAP price on file for this variant (it has no SKU).', $prepared['warnings']);
        $this->assertContains('Product 2: no MAP price on file for SKU SKU2.', $prepared['warnings']);
    }

    public function test_sku_less_variant_without_a_map_row_is_an_error_when_every_item_needs_map(): void
    {
        config(['bundles.map.require_all_skus' => true]);
        $this->fakeCatalog([$this->variantNode(1, ['sku' => null]), $this->variantNode(2)]);
        BundleMapPrice::create(['sku' => 'SKU2', 'map_price' => 1]);

        $prepared = $this->prepare([$this->offerItem(1), $this->offerItem(2)]);

        $this->assertContains('Product 1: no MAP price on file for this variant (it has no SKU).', $prepared['errors']);
        $this->assertNotContains('Product 2: no MAP price on file for SKU SKU2.', $prepared['errors']);
    }

    public function test_sku_less_variant_with_a_variant_map_row_is_checked(): void
    {
        $this->fakeCatalog([$this->variantNode(1, ['sku' => null]), $this->variantNode(2)]);
        BundleMapPrice::create(['variant_id' => self::variantId(1), 'sku' => null, 'map_price' => 19]);

        $prepared = $this->prepare([$this->offerItem(1), $this->offerItem(2)]);

        $this->assertContains('Product 1: the discounted price 18.00 is below its MAP of 19.00.', $prepared['errors']);
    }

    public function test_sku_less_variant_map_breach_is_only_a_warning_when_enforcement_is_off(): void
    {
        config(['bundles.map.enforce' => false]);
        $this->fakeCatalog([$this->variantNode(1, ['sku' => null]), $this->variantNode(2)]);
        BundleMapPrice::create(['variant_id' => self::variantId(1), 'sku' => null, 'map_price' => 19]);

        $prepared = $this->prepare([$this->offerItem(1), $this->offerItem(2)]);

        $this->assertContains('Product 1: the discounted price 18.00 is below its MAP of 19.00.', $prepared['warnings']);
        $this->assertSame([], $prepared['errors']);
    }

    public function test_a_mix_of_sku_and_sku_less_items_passes(): void
    {
        $this->fakeCatalog([$this->variantNode(1, ['sku' => null]), $this->variantNode(2), $this->variantNode(3, ['sku' => null])]);

        $prepared = $this->prepare([$this->offerItem(1), $this->offerItem(2), $this->offerItem(3)]);

        $this->assertSame([], $prepared['errors']);
        $this->assertSame([null, 'SKU2', null], array_column($prepared['items'], 'sku'));
    }
}
