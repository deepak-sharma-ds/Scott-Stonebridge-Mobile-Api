<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use App\Models\Funnels\FunnelItem;
use App\Services\Funnels\FunnelDefaults;
use App\Services\Funnels\FunnelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * Offer Products: variants of one product grouped, the Default Offer Item, the Variant Selection setting
 * and the configurable limits (ADR 0031, ticket 01).
 */
class FunnelOfferProductTest extends TestCase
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
     * @return array<string, mixed>
     */
    protected function row(int $product, int $variant, bool $default = false, int $position = 0): array
    {
        return [
            'product_id' => "gid://shopify/Product/{$product}",
            'variant_id' => self::variantId($variant),
            'position' => $position,
            'is_default' => $default,
        ];
    }

    protected function service(): FunnelService
    {
        return app(FunnelService::class);
    }

    /**
     * Catalog with product 1 (variants 11, 12, 13) and product 2 (variant 21).
     */
    protected function fakeThreeVariantCatalog(): void
    {
        $this->fakeCatalog([
            $this->variantNode(11, ['product' => 1, 'variant' => 'S']),
            $this->variantNode(12, ['product' => 1, 'variant' => 'M']),
            $this->variantNode(13, ['product' => 1, 'variant' => 'L']),
            $this->variantNode(21, ['product' => 2]),
        ]);
    }

    protected function postDraft(array $body)
    {
        return $this->postJson('/api/shopify-app/funnels/draft', $body, $this->sessionHeaders());
    }

    protected function putDraft(Funnel $funnel, array $body)
    {
        return $this->putJson("/api/shopify-app/funnels/{$funnel->id}/draft", $body, $this->sessionHeaders());
    }

    // ------------------------------------------------------------------ grouping

    public function test_dropdown_keeps_a_products_variants_together_in_order_of_first_appearance(): void
    {
        $items = [$this->row(1, 11, position: 0), $this->row(2, 21, position: 1), $this->row(1, 12, position: 2), $this->row(1, 13, position: 3)];

        $arranged = $this->service()->arrangeItems($items, Funnel::VARIANTS_DROPDOWN);

        $this->assertSame([11, 12, 13, 21], array_map(fn ($i) => (int) basename($i['variant_id']), $arranged));
        $this->assertSame([0, 1, 2, 3], array_column($arranged, 'position'));
    }

    public function test_the_first_variant_is_the_default_when_none_is_flagged(): void
    {
        $arranged = $this->service()->arrangeItems(
            [$this->row(1, 11), $this->row(1, 12), $this->row(2, 21)],
            Funnel::VARIANTS_DROPDOWN,
        );

        $this->assertSame([true, false, true], array_column($arranged, 'is_default'));
    }

    public function test_a_flagged_variant_is_the_default(): void
    {
        $arranged = $this->service()->arrangeItems(
            [$this->row(1, 11), $this->row(1, 12, default: true), $this->row(1, 13)],
            Funnel::VARIANTS_DROPDOWN,
        );

        $this->assertSame([false, true, false], array_column($arranged, 'is_default'));
    }

    public function test_two_defaults_in_one_product_are_rejected_in_dropdown_mode(): void
    {
        try {
            $this->service()->arrangeItems(
                [$this->row(1, 11, default: true), $this->row(1, 12, default: true)],
                Funnel::VARIANTS_DROPDOWN,
            );
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items.1.is_default', $e->errors());
        }
    }

    public function test_separate_mode_leaves_the_items_as_they_are(): void
    {
        $items = [$this->row(1, 11, default: true, position: 0), $this->row(2, 21, position: 1), $this->row(1, 12, default: true, position: 2)];

        $this->assertSame($items, $this->service()->arrangeItems($items, Funnel::VARIANTS_SEPARATE));
    }

    public function test_offer_products_group_by_product_in_dropdown_mode_and_by_variant_in_separate_mode(): void
    {
        $items = [$this->row(1, 11), $this->row(1, 12, default: true), $this->row(2, 21)];

        $dropdown = $this->service()->offerProducts($items, Funnel::VARIANTS_DROPDOWN);
        $this->assertCount(2, $dropdown);
        $this->assertSame('gid://shopify/Product/1', $dropdown[0]['product_id']);
        $this->assertSame(self::variantId(12), $dropdown[0]['default_variant_id']);
        $this->assertCount(2, $dropdown[0]['items']);
        $this->assertSame(self::variantId(21), $dropdown[1]['default_variant_id']);

        $separate = $this->service()->offerProducts($items, Funnel::VARIANTS_SEPARATE);
        $this->assertCount(3, $separate);
        $this->assertSame(self::variantId(11), $separate[0]['default_variant_id']);
        $this->assertCount(1, $separate[1]['items']);
    }

    public function test_offer_products_accept_funnel_item_models(): void
    {
        $funnel = Funnel::create([
            'shop_domain' => self::SHOP, 'name' => 'F', 'trigger' => [], 'placements' => [], 'settings' => [], 'design' => [], 'translations' => [],
        ]);
        foreach ([$this->row(1, 11), $this->row(1, 12, default: true)] as $row) {
            $funnel->items()->create($row + ['product_title' => 'P', 'quantity' => 1]);
        }

        $products = $this->service()->offerProducts($funnel->items, Funnel::VARIANTS_DROPDOWN);

        $this->assertCount(1, $products);
        $this->assertSame(self::variantId(12), $products[0]['default_variant_id']);
    }

    // ------------------------------------------------------------------ saving

    public function test_a_draft_saves_the_default_flag_and_contiguous_positions_in_dropdown_mode(): void
    {
        $this->fakeThreeVariantCatalog();

        $response = $this->postDraft([
            'settings' => ['variant_selection' => 'dropdown'],
            'items' => [
                $this->offerItem(11),
                $this->offerItem(21),
                $this->offerItem(12) + ['is_default' => true],
            ],
        ])->assertOk();

        $funnel = Funnel::findOrFail($response->json('data.id'));
        $items = $funnel->items;

        $this->assertSame([11, 12, 21], $items->map(fn ($i) => (int) basename($i->variant_id))->all());
        $this->assertSame([0, 1, 2], $items->pluck('position')->all());
        $this->assertSame([false, true, true], $items->pluck('is_default')->all());
    }

    public function test_a_draft_with_only_items_keeps_the_stored_variant_selection(): void
    {
        $this->fakeThreeVariantCatalog();
        $funnel = Funnel::findOrFail($this->postDraft(['settings' => ['variant_selection' => 'dropdown'], 'draft_step' => 1])->assertOk()->json('data.id'));

        $this->putDraft($funnel, ['items' => [$this->offerItem(11), $this->offerItem(21), $this->offerItem(12)]])->assertOk();

        $this->assertSame([11, 12, 21], $funnel->fresh()->items->map(fn ($i) => (int) basename($i->variant_id))->all());
    }

    public function test_a_separate_draft_keeps_the_items_in_the_order_sent(): void
    {
        $this->fakeThreeVariantCatalog();

        $response = $this->postDraft([
            'settings' => ['variant_selection' => 'separate'],
            'items' => [$this->offerItem(11), $this->offerItem(21), $this->offerItem(12)],
        ])->assertOk();

        $items = Funnel::findOrFail($response->json('data.id'))->items;
        $this->assertSame([11, 21, 12], $items->map(fn ($i) => (int) basename($i->variant_id))->all());
        $this->assertSame([false, false, false], $items->pluck('is_default')->all());
    }

    public function test_two_defaults_in_a_product_fail_a_draft_save_and_store_nothing(): void
    {
        $this->fakeThreeVariantCatalog();

        $this->postDraft([
            'settings' => ['variant_selection' => 'dropdown'],
            'items' => [$this->offerItem(11) + ['is_default' => true], $this->offerItem(12) + ['is_default' => true]],
        ])->assertStatus(422)->assertJsonValidationErrors(['items.1.is_default']);

        $this->assertDatabaseCount('funnels', 0);
    }

    public function test_save_stores_the_arranged_items_and_duplicate_copies_the_default_flag(): void
    {
        $this->fakeThreeVariantCatalog();
        $data = $this->funnelInput([
            $this->offerItem(11),
            $this->offerItem(21),
            $this->offerItem(12) + ['is_default' => true],
        ]) + ['name' => 'Dropdown funnel'];
        $data['settings'] = ['variant_selection' => 'dropdown'];

        $funnel = $this->service()->save(null, $data, $this->service()->prepare($data));

        $this->assertSame([11, 12, 21], $funnel->items->map(fn ($i) => (int) basename($i->variant_id))->all());
        $this->assertSame([false, true, true], $funnel->items->pluck('is_default')->all());

        $copyId = $this->postJson("/api/shopify-app/funnels/{$funnel->id}/duplicate", [], $this->sessionHeaders())
            ->assertOk()->json('data.id');

        $this->assertSame([false, true, true], FunnelItem::where('funnel_id', $copyId)->orderBy('position')->pluck('is_default')->all());
    }

    // ------------------------------------------------------------------ settings and defaults

    public function test_the_default_variant_selection_follows_the_config_and_the_discount_mode(): void
    {
        config(['bundles.discount_mode' => 'function', 'bundles.funnel.variant_selection' => 'dropdown']);
        $this->assertSame('dropdown', FunnelDefaults::variantSelection());

        config(['bundles.funnel.variant_selection' => 'separate']);
        $this->assertSame('separate', FunnelDefaults::variantSelection());

        config(['bundles.funnel.variant_selection' => 'nonsense']);
        $this->assertSame('separate', FunnelDefaults::variantSelection());

        config(['bundles.discount_mode' => 'native', 'bundles.funnel.variant_selection' => 'dropdown']);
        $this->assertSame('separate', FunnelDefaults::variantSelection());
    }

    public function test_the_defaults_endpoint_returns_the_new_setting_and_translation(): void
    {
        config(['bundles.funnel.variant_selection' => 'dropdown']);

        $this->getJson('/api/shopify-app/funnels/defaults', $this->sessionHeaders())
            ->assertOk()
            ->assertJsonPath('settings.variant_selection', 'dropdown')
            ->assertJsonPath('translations.variant_label', 'Choose an option');
    }

    public function test_a_stored_funnel_without_the_setting_reads_the_configured_default(): void
    {
        config(['bundles.funnel.variant_selection' => 'separate']);

        $this->assertSame('separate', FunnelDefaults::merge('settings', ['popup_delay' => 3])['variant_selection']);
    }

    public function test_an_unknown_variant_selection_or_default_flag_is_rejected(): void
    {
        $this->postDraft(['settings' => ['variant_selection' => 'carousel']])
            ->assertStatus(422)->assertJsonValidationErrors(['settings.variant_selection']);

        $this->postDraft(['items' => [$this->offerItem(11) + ['is_default' => 'maybe']]])
            ->assertStatus(422)->assertJsonValidationErrors(['items.0.is_default']);
    }

    // ------------------------------------------------------------------ limits

    public function test_the_item_limit_comes_from_the_config(): void
    {
        config(['bundles.funnel.max_items' => 2]);
        $items = [$this->offerItem(11), $this->offerItem(12), $this->offerItem(13)];

        $this->postDraft(['items' => $items])->assertStatus(422)->assertJsonValidationErrors(['items']);
        $this->postJson('/api/shopify-app/funnels/preview', ['items' => $items], $this->sessionHeaders())
            ->assertStatus(422)->assertJsonValidationErrors(['items']);
        $this->postJson('/api/shopify-app/funnels', ['name' => 'Too many', 'items' => $items, 'trigger' => ['all' => true]], $this->sessionHeaders())
            ->assertStatus(422)->assertJsonValidationErrors(['items']);
    }

    public function test_more_than_twenty_items_are_allowed_under_the_default_limit(): void
    {
        $this->assertSame(20, config('bundles.funnel.max_products'));
        $this->assertSame(100, config('bundles.funnel.max_items'));

        $this->fakeCatalog(array_map(fn ($n) => $this->variantNode($n, ['product' => 1]), range(1, 21)));

        $this->postDraft(['items' => array_map(fn ($n) => $this->offerItem($n, 1), range(1, 21))])->assertOk();
    }
}
