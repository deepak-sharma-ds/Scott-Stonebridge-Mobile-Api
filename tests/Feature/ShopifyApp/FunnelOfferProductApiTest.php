<?php

namespace Tests\Feature\ShopifyApp;

use App\Http\Controllers\ShopifyApp\FunnelApiController;
use App\Models\Funnels\Funnel;
use App\Services\Funnels\FunnelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * Offer Products in the funnel API responses: detail, list, preview and draft (ADR 0031, ticket 03).
 */
class FunnelOfferProductApiTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        config(['bundles.discount_mode' => 'function']);

        // Product 1 has variants 11 (S, 10.00) and 12 (M, 30.00); product 2 has variant 21 (20.00).
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1, 'variant' => 'S', 'price' => '10.00']),
            $this->variantNode(12, ['product' => 1, 'variant' => 'M', 'price' => '30.00']),
            $this->variantNode(21, ['product' => 2, 'price' => '20.00']),
        ]);
    }

    /**
     * @param  array<int, array>  $items
     */
    protected function makeFunnel(string $name, string $mode, array $items): Funnel
    {
        $data = $this->funnelInput($items) + ['name' => $name];
        $data['settings'] = ['variant_selection' => $mode];
        $service = app(FunnelService::class);

        return $service->save(null, $data, $service->prepare($data));
    }

    /**
     * @return array<int, array>
     */
    protected function standardItems(): array
    {
        return [
            $this->offerItem(11, 2),
            $this->offerItem(12, 3) + ['is_default' => true],
            $this->offerItem(21, 1),
        ];
    }

    protected function showFunnel(Funnel $funnel)
    {
        return $this->getJson("/api/shopify-app/funnels/{$funnel->id}", $this->sessionHeaders())->assertOk();
    }

    public function test_the_detail_groups_variants_into_offer_products_in_dropdown_mode(): void
    {
        $funnel = $this->makeFunnel('Dropdown', 'dropdown', $this->standardItems());

        $response = $this->showFunnel($funnel);

        $response->assertJsonCount(3, 'data.items')
            ->assertJsonPath('data.items.0.is_default', false)
            ->assertJsonPath('data.items.1.is_default', true)
            ->assertJsonCount(2, 'data.offer_products')
            ->assertJsonPath('data.offer_products.0.product_id', 'gid://shopify/Product/1')
            ->assertJsonPath('data.offer_products.0.product_title', 'Product 1')
            ->assertJsonPath('data.offer_products.0.handle', 'product-1')
            ->assertJsonPath('data.offer_products.0.default_variant_id', self::variantId(12))
            ->assertJsonPath('data.offer_products.0.min_quantity', 2)
            ->assertJsonPath('data.offer_products.0.variants', [self::variantId(11), self::variantId(12)])
            ->assertJsonPath('data.offer_products.1.default_variant_id', self::variantId(21))
            ->assertJsonPath('data.offer_products.1.variants', [self::variantId(21)]);
    }

    public function test_the_detail_has_one_single_variant_offer_product_per_variant_in_separate_mode(): void
    {
        $funnel = $this->makeFunnel('Separate', 'separate', $this->standardItems());

        $this->showFunnel($funnel)
            ->assertJsonCount(3, 'data.offer_products')
            ->assertJsonPath('data.offer_products.0.variants', [self::variantId(11)])
            ->assertJsonPath('data.offer_products.1.variants', [self::variantId(12)])
            ->assertJsonPath('data.offer_products.2.variants', [self::variantId(21)]);
    }

    public function test_items_count_counts_each_offer_product_once_at_its_default_quantity(): void
    {
        $dropdown = $this->makeFunnel('Dropdown', 'dropdown', $this->standardItems());
        $separate = $this->makeFunnel('Separate', 'separate', $this->standardItems());

        $this->assertSame(4, $this->showFunnel($dropdown)->json('data.items_count')); // 3 (default M) + 1
        $this->assertSame(6, $this->showFunnel($separate)->json('data.items_count')); // 2 + 3 + 1, as before

        $rows = collect($this->getJson('/api/shopify-app/funnels', $this->sessionHeaders())->assertOk()->json('data'))->keyBy('name');
        $this->assertSame(4, $rows['Dropdown']['items_count']);
        $this->assertSame(6, $rows['Separate']['items_count']);
    }

    public function test_checkout_labels_count_offer_products_by_their_default_variant(): void
    {
        $items = [
            $this->offerItem(11, 1, 'percentage', 10),
            $this->offerItem(12, 1, 'percentage', 20) + ['is_default' => true],
            $this->offerItem(21, 1, 'percentage', 10),
        ];

        $dropdown = $this->makeFunnel('Dropdown', 'dropdown', $items);
        $separate = $this->makeFunnel('Separate', 'separate', $items);

        // Dropdown: product 1 is labelled by its default (20%), product 2 by 10%.
        $this->assertEqualsCanonicalizing(
            [['title' => 'BUNDLE OFFER 20% OFF', 'items' => 1], ['title' => 'BUNDLE OFFER 10% OFF', 'items' => 1]],
            $this->showFunnel($dropdown)->json('data.discounts'),
        );
        // Separate: one label per variant, as before.
        $this->assertEqualsCanonicalizing(
            [['title' => 'BUNDLE OFFER 10% OFF', 'items' => 2], ['title' => 'BUNDLE OFFER 20% OFF', 'items' => 1]],
            $this->showFunnel($separate)->json('data.discounts'),
        );
    }

    public function test_a_draft_response_carries_the_offer_products(): void
    {
        $this->postJson('/api/shopify-app/funnels/draft', [
            'settings' => ['variant_selection' => 'dropdown'],
            'items' => [$this->offerItem(11, 1), $this->offerItem(21, 1), $this->offerItem(12, 1) + ['is_default' => true]],
        ], $this->sessionHeaders())
            ->assertOk()
            ->assertJsonCount(2, 'data.offer_products')
            ->assertJsonPath('data.offer_products.0.variants', [self::variantId(11), self::variantId(12)])
            ->assertJsonPath('data.offer_products.0.default_variant_id', self::variantId(12))
            ->assertJsonPath('data.items.1.is_default', true);
    }

    public function test_the_preview_returns_is_default_and_each_offer_product_at_its_default_variant(): void
    {
        $response = $this->postJson('/api/shopify-app/funnels/preview', [
            'items' => [$this->offerItem(11, 1), $this->offerItem(12, 1) + ['is_default' => true], $this->offerItem(21, 1)],
            'trigger' => ['all' => true],
            'settings' => ['variant_selection' => 'dropdown'],
        ], $this->sessionHeaders())->assertOk();

        $response->assertJsonPath('items.0.is_default', false)
            ->assertJsonPath('items.1.is_default', true)
            ->assertJsonPath('items.1.price', 30)
            ->assertJsonCount(2, 'offer_products')
            ->assertJsonPath('offer_products.0.default_variant_id', self::variantId(12))
            ->assertJsonPath('offer_products.0.variants', [self::variantId(11), self::variantId(12)])
            ->assertJsonPath('offer_products.0.price', 30)
            ->assertJsonPath('offer_products.0.discounted', 27)
            ->assertJsonPath('offer_products.0.discounted_line', 27)
            ->assertJsonPath('offer_products.1.price', 20)
            ->assertJsonPath('totals.total', 50);
    }

    public function test_the_preview_in_separate_mode_has_one_offer_product_per_variant(): void
    {
        $this->postJson('/api/shopify-app/funnels/preview', [
            'items' => [$this->offerItem(11, 1), $this->offerItem(12, 1), $this->offerItem(21, 1)],
            'trigger' => ['all' => true],
            'settings' => ['variant_selection' => 'separate'],
        ], $this->sessionHeaders())
            ->assertOk()
            ->assertJsonCount(3, 'offer_products')
            ->assertJsonPath('totals.total', 60);
    }

    public function test_the_resume_check_input_carries_the_default_flag(): void
    {
        $funnel = $this->makeFunnel('Dropdown', 'dropdown', $this->standardItems());

        $method = new ReflectionMethod(FunnelApiController::class, 'inputFrom');
        $input = $method->invoke(app(FunnelApiController::class), $funnel->load('items'));

        $this->assertSame([false, true, true], array_column($input['items'], 'is_default'));
        $this->assertSame('dropdown', $input['settings']['variant_selection']);
    }

    public function test_a_duplicate_keeps_the_offer_products_and_defaults(): void
    {
        $funnel = $this->makeFunnel('Dropdown', 'dropdown', $this->standardItems());

        $this->postJson("/api/shopify-app/funnels/{$funnel->id}/duplicate", [], $this->sessionHeaders())
            ->assertOk()
            ->assertJsonCount(2, 'data.offer_products')
            ->assertJsonPath('data.offer_products.0.default_variant_id', self::variantId(12))
            ->assertJsonPath('data.items_count', 4);
    }

    public function test_a_funnel_stored_without_the_setting_is_listed_with_the_configured_default(): void
    {
        config(['bundles.funnel.variant_selection' => 'separate']);
        $funnel = Funnel::create([
            'shop_domain' => self::SHOP, 'name' => 'Old funnel', 'trigger' => ['all' => true], 'placements' => [],
            'settings' => ['popup_delay' => 2], 'design' => [], 'translations' => [],
        ]);
        foreach ([11, 12] as $n) {
            $funnel->items()->create([
                'product_id' => 'gid://shopify/Product/1', 'variant_id' => self::variantId($n), 'product_title' => 'Product 1',
                'quantity' => 2, 'discount_type' => 'percentage', 'discount_value' => 10,
            ]);
        }

        $this->showFunnel($funnel)
            ->assertJsonPath('data.settings.variant_selection', 'separate')
            ->assertJsonCount(2, 'data.offer_products')
            ->assertJsonPath('data.items_count', 4);
    }
}
