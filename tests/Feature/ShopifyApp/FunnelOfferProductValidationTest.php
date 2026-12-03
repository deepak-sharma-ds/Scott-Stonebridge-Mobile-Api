<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Bundles\BundleMapPrice;
use App\Models\Funnels\Funnel;
use App\Services\Funnels\FunnelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * Funnel validation by Offer Product: at least 2 different products, limits from config, the dropdown needing
 * the function discount mode, totals and stock on the Default Offer Item (ADR 0031, ticket 02).
 */
class FunnelOfferProductValidationTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        config(['bundles.discount_mode' => 'function']);
    }

    /**
     * @param  array<int, array>  $items
     * @return array{items: array, errors: array, warnings: array, totals: array}
     */
    protected function prepare(array $items, string $mode = Funnel::VARIANTS_DROPDOWN): array
    {
        $data = $this->funnelInput($items);
        $data['settings'] = ['variant_selection' => $mode];

        return app(FunnelService::class)->prepare($data);
    }

    protected function assertHasMessage(array $messages, string $needle): void
    {
        $this->assertTrue(
            collect($messages)->contains(fn ($m) => str_contains($m, $needle)),
            "No message contains \"{$needle}\". Got: ".json_encode($messages),
        );
    }

    protected function assertNoMessage(array $messages, string $needle): void
    {
        $this->assertFalse(
            collect($messages)->contains(fn ($m) => str_contains($m, $needle)),
            "A message contains \"{$needle}\". Got: ".json_encode($messages),
        );
    }

    // ------------------------------------------------------------------ 2 different products

    public function test_two_variants_of_one_product_plus_another_product_is_a_valid_bundle(): void
    {
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1, 'variant' => 'S']),
            $this->variantNode(12, ['product' => 1, 'variant' => 'M']),
            $this->variantNode(21, ['product' => 2]),
        ]);

        $result = $this->prepare([$this->offerItem(11, 1), $this->offerItem(12, 1), $this->offerItem(21, 1)]);

        $this->assertSame([], $result['errors']);
    }

    public function test_variants_of_a_single_product_do_not_make_a_bundle(): void
    {
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1, 'variant' => 'S']),
            $this->variantNode(12, ['product' => 1, 'variant' => 'M']),
        ]);

        foreach ([Funnel::VARIANTS_DROPDOWN, Funnel::VARIANTS_SEPARATE] as $mode) {
            $result = $this->prepare([$this->offerItem(11, 1), $this->offerItem(12, 1)], $mode);

            $this->assertHasMessage($result['errors'], 'at least 2 different products');
        }
    }

    public function test_a_quantity_of_two_of_one_product_does_not_make_a_bundle(): void
    {
        $this->fakeCatalog([$this->variantNode(11)]);

        $result = $this->prepare([$this->offerItem(11, 2)], Funnel::VARIANTS_SEPARATE);

        $this->assertHasMessage($result['errors'], 'at least 2 different products');
    }

    public function test_two_different_products_with_quantity_one_each_is_valid_in_separate_mode(): void
    {
        $this->fakeCatalog([$this->variantNode(11), $this->variantNode(21)]);

        $result = $this->prepare([$this->offerItem(11, 1), $this->offerItem(21, 1)], Funnel::VARIANTS_SEPARATE);

        $this->assertSame([], $result['errors']);
    }

    // ------------------------------------------------------------------ limits

    public function test_the_product_limit_comes_from_the_config(): void
    {
        config(['bundles.funnel.max_products' => 2]);
        $this->fakeCatalog([$this->variantNode(11), $this->variantNode(21), $this->variantNode(31)]);

        $result = $this->prepare([$this->offerItem(11, 1), $this->offerItem(21, 1), $this->offerItem(31, 1)]);

        $this->assertHasMessage($result['errors'], 'at most 2 different products (this one has 3)');
    }

    public function test_the_variant_limit_comes_from_the_config(): void
    {
        config(['bundles.funnel.max_items' => 2]);
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1]),
            $this->variantNode(12, ['product' => 1]),
            $this->variantNode(21, ['product' => 2]),
        ]);

        $result = $this->prepare([$this->offerItem(11, 1), $this->offerItem(12, 1), $this->offerItem(21, 1)]);

        $this->assertHasMessage($result['errors'], 'at most 2 variants in total (this one has 3)');
        $this->assertNoMessage($result['errors'], 'different products');
    }

    // ------------------------------------------------------------------ discount mode and defaults

    public function test_the_dropdown_needs_the_function_discount_mode(): void
    {
        config(['bundles.discount_mode' => 'native']);
        $this->fakeCatalog([$this->variantNode(11), $this->variantNode(21)]);
        $items = [$this->offerItem(11, 1), $this->offerItem(21, 1)];

        $this->assertHasMessage($this->prepare($items, Funnel::VARIANTS_DROPDOWN)['errors'], 'needs the function discount mode');
        $this->assertSame([], $this->prepare($items, Funnel::VARIANTS_SEPARATE)['errors']);

        config(['bundles.discount_mode' => 'function']);
        $this->assertSame([], $this->prepare($items, Funnel::VARIANTS_DROPDOWN)['errors']);
    }

    public function test_two_defaults_in_one_product_is_an_error_in_dropdown_mode_only(): void
    {
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1]),
            $this->variantNode(12, ['product' => 1]),
            $this->variantNode(21, ['product' => 2]),
        ]);
        $items = [$this->offerItem(11, 1) + ['is_default' => true], $this->offerItem(12, 1) + ['is_default' => true], $this->offerItem(21, 1)];

        $this->assertHasMessage($this->prepare($items, Funnel::VARIANTS_DROPDOWN)['errors'], 'only one variant can be the default');
        $this->assertNoMessage($this->prepare($items, Funnel::VARIANTS_SEPARATE)['errors'], 'default');
    }

    // ------------------------------------------------------------------ totals

    protected function fakePricedCatalog(): void
    {
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1, 'price' => '10.00']),
            $this->variantNode(12, ['product' => 1, 'price' => '30.00']),
            $this->variantNode(21, ['product' => 2, 'price' => '20.00']),
        ]);
    }

    public function test_dropdown_totals_use_the_default_variant_of_each_product(): void
    {
        $this->fakePricedCatalog();

        $result = $this->prepare([$this->offerItem(11, 1), $this->offerItem(12, 1) + ['is_default' => true], $this->offerItem(21, 1)]);

        $this->assertSame(50.0, $result['totals']['total']);
        $this->assertSame(45.0, $result['totals']['discounted']);
        $this->assertSame(5.0, $result['totals']['savings']);
        $this->assertSame(10.0, $result['totals']['savings_pct']);
    }

    public function test_dropdown_totals_use_the_first_variant_when_no_default_is_flagged(): void
    {
        $this->fakePricedCatalog();

        $result = $this->prepare([$this->offerItem(11, 1), $this->offerItem(12, 1), $this->offerItem(21, 1)]);

        $this->assertSame(30.0, $result['totals']['total']);
        $this->assertSame(27.0, $result['totals']['discounted']);
    }

    public function test_separate_totals_still_add_up_every_variant(): void
    {
        $this->fakePricedCatalog();

        $result = $this->prepare([$this->offerItem(11, 1), $this->offerItem(12, 1), $this->offerItem(21, 1)], Funnel::VARIANTS_SEPARATE);

        $this->assertSame(60.0, $result['totals']['total']);
        $this->assertSame(54.0, $result['totals']['discounted']);
    }

    // ------------------------------------------------------------------ bundle stock

    public function test_bundle_stock_is_the_minimum_over_products_of_the_best_variant(): void
    {
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1, 'stock' => 10]),
            $this->variantNode(12, ['product' => 1, 'stock' => 4]),
            $this->variantNode(21, ['product' => 2, 'stock' => 6]),
        ]);

        $result = $this->prepare([$this->offerItem(11, 2), $this->offerItem(12, 2), $this->offerItem(21, 2)]);

        // product 1: best of 10/2 and 4/2 = 5; product 2: 6/2 = 3
        $this->assertSame(3, $result['totals']['bundle_stock']);
    }

    public function test_a_product_with_an_untracked_variant_does_not_limit_the_bundle(): void
    {
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1, 'stock' => 0]),
            $this->variantNode(12, ['product' => 1]),
            $this->variantNode(21, ['product' => 2, 'stock' => 6]),
        ]);

        $result = $this->prepare([$this->offerItem(11, 2), $this->offerItem(12, 2), $this->offerItem(21, 2)]);

        $this->assertSame(3, $result['totals']['bundle_stock']);
    }

    public function test_bundle_stock_is_null_when_nothing_is_tracked(): void
    {
        $this->fakeCatalog([$this->variantNode(11), $this->variantNode(21)]);

        $this->assertNull($this->prepare([$this->offerItem(11, 1), $this->offerItem(21, 1)])['totals']['bundle_stock']);
    }

    public function test_separate_bundle_stock_is_still_the_minimum_over_all_variants(): void
    {
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1, 'stock' => 10]),
            $this->variantNode(12, ['product' => 1, 'stock' => 4]),
            $this->variantNode(21, ['product' => 2, 'stock' => 6]),
        ]);

        $result = $this->prepare([$this->offerItem(11, 2), $this->offerItem(12, 2), $this->offerItem(21, 2)], Funnel::VARIANTS_SEPARATE);

        $this->assertSame(2, $result['totals']['bundle_stock']);
    }

    // ------------------------------------------------------------------ stock warnings

    public function test_some_sold_out_variants_give_a_mild_warning_for_the_product(): void
    {
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1, 'variant' => 'S', 'stock' => 0]),
            $this->variantNode(12, ['product' => 1, 'variant' => 'M', 'stock' => 50]),
            $this->variantNode(21, ['product' => 2]),
        ]);

        $result = $this->prepare([$this->offerItem(11, 1), $this->offerItem(12, 1), $this->offerItem(21, 1)]);

        $this->assertSame([], $result['errors']);
        $this->assertHasMessage($result['warnings'], 'Some variants of Product 1 are low or sold out');
        $this->assertHasMessage($result['warnings'], 'Product 1 (S): 0 in stock');
        $this->assertNoMessage($result['warnings'], 'Every variant');
    }

    public function test_all_variants_sold_out_give_a_strong_warning_and_never_an_error(): void
    {
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1, 'stock' => 0]),
            $this->variantNode(12, ['product' => 1, 'stock' => 0]),
            $this->variantNode(21, ['product' => 2]),
        ]);

        $result = $this->prepare([$this->offerItem(11, 1), $this->offerItem(12, 1), $this->offerItem(21, 1)]);

        $this->assertSame([], $result['errors']);
        $this->assertHasMessage($result['warnings'], 'Every variant of Product 1 is sold out');
        $this->assertNoMessage($result['warnings'], 'Some variants');
    }

    public function test_variants_that_continue_selling_are_low_but_not_sold_out(): void
    {
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1, 'stock' => 0, 'continue_selling' => true]),
            $this->variantNode(12, ['product' => 1, 'stock' => 0, 'continue_selling' => true]),
            $this->variantNode(21, ['product' => 2]),
        ]);

        $result = $this->prepare([$this->offerItem(11, 1), $this->offerItem(12, 1), $this->offerItem(21, 1)]);

        $this->assertHasMessage($result['warnings'], 'Some variants of Product 1 are low or sold out');
        $this->assertNoMessage($result['warnings'], 'Every variant');
    }

    public function test_a_product_with_one_variant_keeps_the_per_variant_stock_message_in_dropdown_mode(): void
    {
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1]),
            $this->variantNode(21, ['product' => 2, 'stock' => 0]),
        ]);

        $result = $this->prepare([$this->offerItem(11, 1), $this->offerItem(21, 1)]);

        $this->assertHasMessage($result['warnings'], 'Product 2 has only 0 in stock');
    }

    public function test_separate_mode_keeps_the_per_variant_stock_messages(): void
    {
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1, 'variant' => 'S', 'stock' => 0]),
            $this->variantNode(12, ['product' => 1, 'variant' => 'M', 'stock' => 0]),
            $this->variantNode(21, ['product' => 2]),
        ]);

        $result = $this->prepare([$this->offerItem(11, 1), $this->offerItem(12, 1), $this->offerItem(21, 1)], Funnel::VARIANTS_SEPARATE);

        $this->assertHasMessage($result['warnings'], 'Product 1 (S) has only 0 in stock');
        $this->assertHasMessage($result['warnings'], 'Product 1 (M) has only 0 in stock');
        $this->assertNoMessage($result['warnings'], 'Every variant');
    }

    // ------------------------------------------------------------------ per-variant checks and endpoints

    public function test_every_variant_in_the_dropdown_is_still_checked_for_map(): void
    {
        config(['bundles.map.enforce' => true]);
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1, 'price' => '10.00']),
            $this->variantNode(12, ['product' => 1, 'price' => '30.00']),
            $this->variantNode(21, ['product' => 2]),
        ]);
        BundleMapPrice::create(['sku' => 'SKU12', 'variant_id' => self::variantId(12), 'product_id' => 'gid://shopify/Product/1', 'map_price' => 29]);

        $result = $this->prepare([$this->offerItem(11, 1), $this->offerItem(12, 1), $this->offerItem(21, 1)]);

        $this->assertHasMessage($result['errors'], 'below its MAP of 29.00');
    }

    public function test_saving_a_single_product_funnel_returns_the_error_in_the_wizard_format(): void
    {
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1]),
            $this->variantNode(12, ['product' => 1]),
        ]);

        $this->postJson('/api/shopify-app/funnels', [
            'name' => 'One product',
            'items' => [$this->offerItem(11, 1), $this->offerItem(12, 1)],
            'trigger' => ['all' => true],
            'settings' => ['variant_selection' => 'dropdown'],
        ], $this->sessionHeaders())
            ->assertStatus(422)
            ->assertJsonPath('message', 'The funnel could not be saved.')
            ->assertJsonFragment(['A bundle needs at least 2 different products. Variants of the same product count once.']);

        $this->assertDatabaseCount('funnels', 0);
    }

    public function test_resuming_a_funnel_that_breaks_the_two_products_rule_is_refused(): void
    {
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1]),
            $this->variantNode(12, ['product' => 1]),
        ]);
        $funnel = Funnel::create([
            'shop_domain' => self::SHOP, 'name' => 'Old funnel', 'status' => Funnel::INACTIVE, 'published_at' => now(),
            'trigger' => ['all' => true], 'placements' => [], 'settings' => ['variant_selection' => 'separate'], 'design' => [], 'translations' => [],
        ]);
        foreach ([11, 12] as $n) {
            $funnel->items()->create([
                'product_id' => 'gid://shopify/Product/1', 'variant_id' => self::variantId($n), 'product_title' => 'Product 1',
                'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10,
            ]);
        }

        $this->postJson("/api/shopify-app/funnels/{$funnel->id}/status", ['status' => 'active'], $this->sessionHeaders())
            ->assertStatus(422)
            ->assertJsonPath('message', 'This funnel needs changes before it can be resumed.')
            ->assertJsonFragment(['A bundle needs at least 2 different products. Variants of the same product count once.']);

        $this->assertSame('inactive', $funnel->fresh()->status);
    }

    public function test_the_preview_endpoint_totals_use_the_default_variants(): void
    {
        $this->fakePricedCatalog();

        $this->postJson('/api/shopify-app/funnels/preview', [
            'items' => [$this->offerItem(11, 1), $this->offerItem(12, 1) + ['is_default' => true], $this->offerItem(21, 1)],
            'trigger' => ['all' => true],
            'settings' => ['variant_selection' => 'dropdown'],
        ], $this->sessionHeaders())
            ->assertOk()
            ->assertJsonPath('totals.total', 50)
            ->assertJsonPath('totals.discounted', 45);
    }
}
