<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Bundles\BundleMapPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

class BackfillMapVariantsTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        $this->fakeCatalog([
            $this->variantNode(1, ['sku' => 'UNIQUE1']),
            $this->variantNode(2, ['sku' => 'SHARED']),
            $this->variantNode(3, ['sku' => 'SHARED']),
        ]);
    }

    protected function seedRows(): void
    {
        BundleMapPrice::create(['sku' => 'unique1', 'map_price' => 10]);
        BundleMapPrice::create(['sku' => 'SHARED', 'map_price' => 11]);
        BundleMapPrice::create(['sku' => 'GONE', 'map_price' => 12]);
    }

    public function test_a_unique_sku_is_stamped_and_ambiguous_and_missing_are_left_alone(): void
    {
        $this->seedRows();

        $this->artisan('bundles:backfill-map-variants')
            ->expectsOutputToContain('ambiguous')
            ->expectsOutputToContain('not found')
            ->assertSuccessful();

        $this->assertDatabaseHas('bundle_map_prices', [
            'sku' => 'unique1', 'variant_id' => self::variantId(1), 'product_id' => 'gid://shopify/Product/1', 'label' => 'Product 1', 'map_price' => 10,
        ]);
        $this->assertDatabaseHas('bundle_map_prices', ['sku' => 'SHARED', 'variant_id' => null]);
        $this->assertDatabaseHas('bundle_map_prices', ['sku' => 'GONE', 'variant_id' => null]);
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $this->seedRows();

        $this->artisan('bundles:backfill-map-variants --dry-run')->expectsOutputToContain('would stamp')->assertSuccessful();

        $this->assertSame(0, BundleMapPrice::whereNotNull('variant_id')->count());
    }

    public function test_running_it_twice_is_safe(): void
    {
        $this->seedRows();

        $this->artisan('bundles:backfill-map-variants')->assertSuccessful();
        $this->artisan('bundles:backfill-map-variants')->assertSuccessful();

        $this->assertSame(1, BundleMapPrice::whereNotNull('variant_id')->count());
        $this->assertSame(3, BundleMapPrice::count());
    }

    public function test_a_variant_that_already_has_its_own_entry_is_not_stamped_twice(): void
    {
        BundleMapPrice::create(['variant_id' => self::variantId(1), 'sku' => 'UNIQUE1', 'map_price' => 9]);
        $other = BundleMapPrice::create(['sku' => 'unique1', 'map_price' => 10]);

        $this->artisan('bundles:backfill-map-variants')->expectsOutputToContain('already has its own MAP entry')->assertSuccessful();

        $this->assertNull($other->fresh()->variant_id);
    }

    public function test_shopify_unreachable_stops_and_changes_nothing(): void
    {
        $this->seedRows();
        Http::swap(new Factory);
        Http::fake(['*' => Http::response('boom', 500)]);

        $this->artisan('bundles:backfill-map-variants')->expectsOutputToContain("Couldn't reach Shopify")->assertFailed();

        $this->assertSame(0, BundleMapPrice::whereNotNull('variant_id')->count());
    }
}
