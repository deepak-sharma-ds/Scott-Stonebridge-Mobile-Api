<?php

namespace Tests\Feature\ShopifyApp;

use App\Console\Commands\ImportBundlesToFunnels;
use App\Models\Bundles\Bundle;
use App\Models\Funnels\Funnel;
use App\Services\Bundles\ShopifyApiException;
use App\Services\Funnels\FunnelDefaults;
use App\Services\Funnels\FunnelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * funnels:backfill-variant-selection and the import command's `separate` setting (ADR 0031, ticket 05).
 */
class BackfillFunnelVariantSelectionTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        config(['bundles.discount_mode' => 'function', 'bundles.funnel.variant_selection' => 'dropdown']);
    }

    /**
     * @param  array<string, mixed>  $settings  stored as given (no defaults merged in)
     */
    protected function makeFunnel(string $name, string $status, array $settings): Funnel
    {
        return Funnel::create([
            'shop_domain' => self::SHOP, 'name' => $name, 'status' => $status,
            'trigger' => ['all' => true], 'placements' => [], 'settings' => $settings, 'design' => [], 'translations' => [],
        ]);
    }

    protected function storedSelection(Funnel $funnel): ?string
    {
        return $funnel->fresh()->settings['variant_selection'] ?? null;
    }

    public function test_it_sets_separate_only_on_funnels_with_no_stored_value(): void
    {
        $inactive = $this->makeFunnel('Paused', Funnel::INACTIVE, ['popup_delay' => 4]);
        $draft = $this->makeFunnel('Draft', Funnel::INACTIVE, []);
        $active = $this->makeFunnel('Live', Funnel::ACTIVE, ['popup_delay' => 2]);
        $chosen = $this->makeFunnel('Chosen', Funnel::INACTIVE, ['variant_selection' => 'dropdown']);
        $separate = $this->makeFunnel('Already', Funnel::INACTIVE, ['variant_selection' => 'separate']);
        $this->mock(FunnelSyncService::class, fn ($mock) => $mock->shouldReceive('sync')->once());

        $this->artisan('funnels:backfill-variant-selection')->assertSuccessful();

        $this->assertSame('separate', $this->storedSelection($inactive));
        $this->assertSame('separate', $this->storedSelection($draft));
        $this->assertSame('separate', $this->storedSelection($active));
        $this->assertSame('dropdown', $this->storedSelection($chosen));
        $this->assertSame('separate', $this->storedSelection($separate));
        // Other settings are kept.
        $this->assertSame(4, $inactive->fresh()->settings['popup_delay']);
        $this->assertSame(2, $active->fresh()->settings['popup_delay']);
    }

    public function test_it_keeps_the_updated_time_so_the_funnel_list_order_does_not_change(): void
    {
        Carbon::setTestNow('2026-01-01 10:00:00');
        $funnel = $this->makeFunnel('Old', Funnel::INACTIVE, []);

        Carbon::setTestNow('2026-06-01 10:00:00');
        $this->artisan('funnels:backfill-variant-selection')->assertSuccessful();

        $this->assertSame('2026-01-01 10:00:00', $funnel->fresh()->updated_at->toDateTimeString());
        Carbon::setTestNow();
    }

    public function test_a_dry_run_changes_nothing_and_calls_no_shopify_endpoint(): void
    {
        Http::fake();
        $this->mock(FunnelSyncService::class, fn ($mock) => $mock->shouldReceive('sync')->never());
        $inactive = $this->makeFunnel('Paused', Funnel::INACTIVE, []);
        $active = $this->makeFunnel('Live', Funnel::ACTIVE, []);

        $this->artisan('funnels:backfill-variant-selection --dry-run')
            ->expectsOutputToContain('would set separate, would resync') // the active funnel's row
            ->expectsOutputToContain('would set separate') // the paused funnel's row
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        $this->assertNull($this->storedSelection($inactive));
        $this->assertNull($this->storedSelection($active));
        Http::assertNothingSent();
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->makeFunnel('Paused', Funnel::INACTIVE, []);

        $this->artisan('funnels:backfill-variant-selection')->assertSuccessful();
        $this->artisan('funnels:backfill-variant-selection')
            ->expectsOutputToContain('already has a variant selection')
            ->assertSuccessful();
    }

    public function test_only_active_funnels_are_resynced(): void
    {
        $this->makeFunnel('Paused', Funnel::INACTIVE, []);
        $active = $this->makeFunnel('Live', Funnel::ACTIVE, []);
        $this->mock(FunnelSyncService::class, fn ($mock) => $mock->shouldReceive('sync')
            ->once()
            ->withArgs(fn (Funnel $funnel, string $operation) => $funnel->id === $active->id && $operation === 'resync'));

        $this->artisan('funnels:backfill-variant-selection')
            ->expectsOutputToContain('set separate, resynced')
            ->assertSuccessful();
    }

    public function test_a_failing_resync_is_reported_and_does_not_stop_the_others(): void
    {
        $first = $this->makeFunnel('First', Funnel::ACTIVE, []);
        $second = $this->makeFunnel('Second', Funnel::ACTIVE, []);
        $calls = 0;
        $this->mock(FunnelSyncService::class, fn ($mock) => $mock->shouldReceive('sync')->twice()->andReturnUsing(function () use (&$calls) {
            if (++$calls === 1) {
                throw new RuntimeException('discount limit reached');
            }
        }));

        $this->artisan('funnels:backfill-variant-selection')
            ->expectsOutputToContain('resync FAILED: discount limit reached')
            ->expectsOutputToContain('funnels:resync')
            ->assertFailed();

        $this->assertSame('separate', $this->storedSelection($first));
        $this->assertSame('separate', $this->storedSelection($second));
    }

    public function test_when_shopify_cannot_be_reached_the_remaining_resyncs_are_skipped(): void
    {
        $first = $this->makeFunnel('First', Funnel::ACTIVE, []);
        $second = $this->makeFunnel('Second', Funnel::ACTIVE, []);
        $this->mock(FunnelSyncService::class, fn ($mock) => $mock->shouldReceive('sync')->once()
            ->andThrow(new ShopifyApiException('Could not reach Shopify: timeout')));

        $this->artisan('funnels:backfill-variant-selection')
            ->expectsOutputToContain('resync skipped (Shopify could not be reached)')
            ->assertFailed();

        $this->assertSame('separate', $this->storedSelection($first));
        $this->assertSame('separate', $this->storedSelection($second));
    }

    public function test_deleted_funnels_are_left_alone(): void
    {
        $funnel = $this->makeFunnel('Deleted', Funnel::INACTIVE, []);
        $funnel->delete();

        $this->artisan('funnels:backfill-variant-selection')->assertSuccessful();

        $this->assertNull(Funnel::withTrashed()->find($funnel->id)->settings['variant_selection'] ?? null);
    }

    public function test_a_backfilled_funnel_reads_separate_even_when_new_funnels_default_to_dropdown(): void
    {
        $funnel = $this->makeFunnel('Old', Funnel::INACTIVE, []);
        $this->assertSame('dropdown', FunnelDefaults::merge('settings', $funnel->settings)['variant_selection']);

        $this->artisan('funnels:backfill-variant-selection')->assertSuccessful();

        $this->assertSame('separate', FunnelDefaults::merge('settings', $funnel->fresh()->settings)['variant_selection']);
    }

    // ------------------------------------------------------------------ import command

    protected function makeBundle(): Bundle
    {
        $bundle = Bundle::create(['shop_domain' => self::SHOP, 'title' => 'Old bundle', 'price' => 90, 'compare_at_price' => 100, 'status' => Bundle::STATUS_DRAFT]);
        foreach ([11, 21] as $n) {
            $bundle->components()->create([
                'shopify_product_id' => "gid://shopify/Product/{$n}", 'shopify_variant_id' => self::variantId($n),
                'product_title' => "Product {$n}", 'quantity' => 1,
            ]);
        }

        return $bundle->load('components');
    }

    public function test_imported_bundles_become_separate_funnels(): void
    {
        $data = app(ImportBundlesToFunnels::class)->funnelData($this->makeBundle());

        $this->assertSame('separate', $data['settings']['variant_selection']);
    }

    public function test_the_import_command_stores_the_funnel_as_separate(): void
    {
        $this->makeBundle();
        $this->fakeCatalog([$this->variantNode(11), $this->variantNode(21)]);
        $this->mock(FunnelSyncService::class, fn ($mock) => $mock->shouldReceive('sync'));

        $this->artisan('funnels:import-bundles')->assertSuccessful();

        $this->assertSame('separate', Funnel::firstOrFail()->settings['variant_selection']);
    }
}
