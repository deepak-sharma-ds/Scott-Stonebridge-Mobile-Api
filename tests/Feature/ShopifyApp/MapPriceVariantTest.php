<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Bundles\BundleMapPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

class MapPriceVariantTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
    }

    protected function saveMap(array $data)
    {
        return $this->postJson(route('shopify-app.api.map-prices.store'), $data, $this->sessionHeaders());
    }

    protected function csv(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('map.csv', $content);
    }

    public function test_create_by_variant_id_stores_product_sku_and_label(): void
    {
        $this->fakeCatalog([$this->variantNode(1, ['sku' => null])]);

        $this->saveMap(['variant_id' => self::variantId(1), 'map_price' => 15])
            ->assertOk()
            ->assertJsonPath('data.variant_id', self::variantId(1))
            ->assertJsonPath('data.product_id', 'gid://shopify/Product/1')
            ->assertJsonPath('data.label', 'Product 1')
            ->assertJsonPath('data.sku', null);

        $this->assertDatabaseHas('bundle_map_prices', ['variant_id' => self::variantId(1), 'sku' => null, 'map_price' => 15]);
    }

    public function test_a_numeric_variant_id_is_accepted(): void
    {
        $this->fakeCatalog([$this->variantNode(1)]);

        $this->saveMap(['variant_id' => '1', 'map_price' => 15])->assertOk()->assertJsonPath('data.variant_id', self::variantId(1));
    }

    public function test_create_by_sku_stamps_the_variant_when_the_sku_is_unique(): void
    {
        $this->fakeCatalog([$this->variantNode(1, ['sku' => 'AB1'])]);

        $this->saveMap(['sku' => 'ab1', 'map_price' => 15])
            ->assertOk()
            ->assertJsonPath('data.sku', 'AB1')
            ->assertJsonPath('data.variant_id', self::variantId(1))
            ->assertJsonPath('data.label', 'Product 1');
    }

    public function test_a_shared_sku_leaves_the_variant_empty(): void
    {
        $this->fakeCatalog([$this->variantNode(1, ['sku' => 'SHARED']), $this->variantNode(2, ['sku' => 'SHARED'])]);

        $this->saveMap(['sku' => 'SHARED', 'map_price' => 15])
            ->assertOk()
            ->assertJsonPath('data.variant_id', null)
            ->assertJsonPath('data.label', null);
    }

    public function test_saving_a_sku_again_updates_the_stamped_row_instead_of_duplicating(): void
    {
        $this->fakeCatalog([$this->variantNode(1, ['sku' => 'AB1'])]);
        BundleMapPrice::create(['sku' => 'AB1', 'map_price' => 5]);

        $this->saveMap(['sku' => 'AB1', 'map_price' => 15])->assertOk();

        $this->assertSame(1, BundleMapPrice::count());
        $this->assertDatabaseHas('bundle_map_prices', ['sku' => 'AB1', 'variant_id' => self::variantId(1), 'map_price' => 15]);
    }

    public function test_map_above_the_price_is_rejected_on_both_paths(): void
    {
        $this->fakeCatalog([$this->variantNode(1, ['sku' => 'AB1', 'price' => '20.00'])]);

        $this->saveMap(['variant_id' => self::variantId(1), 'map_price' => 25])->assertStatus(422);
        $this->saveMap(['variant_id' => self::variantId(1), 'map_price' => 25])->assertJsonPath('errors.map_price.0', fn ($m) => str_contains($m, 'higher than the price'));
        $this->saveMap(['sku' => 'AB1', 'map_price' => 25])->assertStatus(422)->assertJsonPath('errors.map_price.0', fn ($m) => str_contains($m, 'higher than the price'));
        $this->assertSame(0, BundleMapPrice::count());
    }

    public function test_unknown_variant_and_unknown_sku_report_under_their_field(): void
    {
        $this->fakeCatalog([$this->variantNode(1)]);

        $this->saveMap(['variant_id' => self::variantId(99), 'map_price' => 5])->assertStatus(422)->assertJsonStructure(['errors' => ['variant_id']]);
        $this->saveMap(['sku' => 'NOPE', 'map_price' => 5])->assertStatus(422)->assertJsonStructure(['errors' => ['sku']]);
    }

    public function test_a_variant_id_or_a_sku_is_required(): void
    {
        $this->saveMap(['map_price' => 5])->assertStatus(422)->assertJsonValidationErrors(['variant_id', 'sku']);
    }

    public function test_the_same_variant_cannot_have_two_entries(): void
    {
        $this->fakeCatalog([$this->variantNode(1)]);
        BundleMapPrice::create(['variant_id' => self::variantId(1), 'sku' => 'SKU1', 'map_price' => 5]);

        $this->saveMap(['variant_id' => self::variantId(1), 'map_price' => 6])
            ->assertStatus(422)
            ->assertJsonPath('errors.variant_id.0', 'Another MAP entry already uses this variant.');
    }

    public function test_update_by_variant_and_duplicate_sku_only_rows_are_blocked(): void
    {
        $this->fakeCatalog([$this->variantNode(1, ['sku' => null]), $this->variantNode(2, ['sku' => 'SHARED']), $this->variantNode(3, ['sku' => 'SHARED'])]);
        $row = BundleMapPrice::create(['variant_id' => self::variantId(1), 'sku' => null, 'map_price' => 5]);
        $taken = BundleMapPrice::create(['sku' => 'SHARED', 'map_price' => 9]);
        $other = BundleMapPrice::create(['sku' => 'OTHER', 'map_price' => 9]);

        $this->putJson(route('shopify-app.api.map-prices.update', $row), ['variant_id' => self::variantId(1), 'map_price' => 12], $this->sessionHeaders())
            ->assertOk();
        $this->assertDatabaseHas('bundle_map_prices', ['id' => $row->id, 'map_price' => 12]);

        $this->putJson(route('shopify-app.api.map-prices.update', $other), ['sku' => 'SHARED', 'map_price' => 12], $this->sessionHeaders())
            ->assertStatus(422)
            ->assertJsonPath('errors.sku.0', 'Another MAP entry already uses this SKU.');
        $this->assertSame(9.0, (float) $taken->fresh()->map_price);
    }

    public function test_shopify_unreachable_returns_503_and_saves_nothing(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);

        $this->saveMap(['variant_id' => self::variantId(1), 'map_price' => 5])->assertStatus(503);
        $this->saveMap(['sku' => 'AB1', 'map_price' => 5])->assertStatus(503);
        $this->assertSame(0, BundleMapPrice::count());
    }

    public function test_the_list_returns_the_new_fields(): void
    {
        BundleMapPrice::create(['variant_id' => self::variantId(1), 'product_id' => 'gid://shopify/Product/1', 'label' => 'Ozempic (1 mg)', 'sku' => null, 'map_price' => 5]);

        $this->getJson(route('shopify-app.api.map-prices.index', ['q' => 'ozem']), $this->sessionHeaders())
            ->assertOk()
            ->assertJsonPath('data.0.variant_id', self::variantId(1))
            ->assertJsonPath('data.0.label', 'Ozempic (1 mg)')
            ->assertJsonPath('data.0.sku', null);
    }

    public function test_csv_with_sku_only_variant_only_both_and_neither(): void
    {
        $this->fakeCatalog([
            $this->variantNode(1, ['sku' => 'AB1']),
            $this->variantNode(2, ['sku' => null]),
            $this->variantNode(3, ['sku' => 'CD3']),
            $this->variantNode(4, ['sku' => 'EF4']),
        ]);

        $csv = "sku,variant_id,map_price,notes\n"
            ."AB1,,10,by sku\n"
            .",2,11,by variant numeric\n"
            .'WRONG,'.self::variantId(3).",12,both: variant wins\n"
            .",,13,neither\n"
            ."EF4,,99,above price\n";

        $response = $this->postJson(route('shopify-app.api.map-prices.import'), ['file' => $this->csv($csv)], $this->sessionHeaders())->assertOk();

        $response->assertJsonPath('imported', 3)->assertJsonPath('skipped', [5])->assertJsonPath('rejected', [6 => 'EF4: The MAP 99.00 is higher than the price of Product 4 in Shopify (20.00). MAP must be at or below the selling price; check the amount.']);
        $this->assertDatabaseHas('bundle_map_prices', ['sku' => 'AB1', 'variant_id' => self::variantId(1), 'map_price' => 10]);
        $this->assertDatabaseHas('bundle_map_prices', ['sku' => null, 'variant_id' => self::variantId(2), 'map_price' => 11]);
        $this->assertDatabaseHas('bundle_map_prices', ['sku' => 'CD3', 'variant_id' => self::variantId(3), 'map_price' => 12]);
        $this->assertDatabaseMissing('bundle_map_prices', ['sku' => 'WRONG']);
    }

    public function test_csv_with_only_a_variant_id_column_is_accepted_and_a_csv_with_neither_is_not(): void
    {
        $this->fakeCatalog([$this->variantNode(2, ['sku' => null])]);

        $this->postJson(route('shopify-app.api.map-prices.import'), ['file' => $this->csv("variant_id,map_price\n2,5\n")], $this->sessionHeaders())
            ->assertOk()->assertJsonPath('imported', 1);

        $this->postJson(route('shopify-app.api.map-prices.import'), ['file' => $this->csv("notes,map_price\nx,5\n")], $this->sessionHeaders())
            ->assertStatus(422);
    }

    public function test_the_sample_csv_shows_both_columns(): void
    {
        $content = $this->get(route('shopify-app.samples.map-prices'))->assertOk()->streamedContent();

        $this->assertStringStartsWith("sku,variant_id,map_price,notes\n", $content);
        $this->assertStringContainsString('POMOZM1,,230.00', $content);
        $this->assertStringContainsString(',49876543210123,95.00', $content);
    }
}
