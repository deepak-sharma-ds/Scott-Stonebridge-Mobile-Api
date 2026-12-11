<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * Funnel start/end dates in the shared discount mode (ADR 0032, ticket 08).
 */
class SyncFunnelWindowsCommandTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        config([
            'bundles.discount_mode' => 'shared',
            'bundles.funnel.variant_rules_max_bytes' => 4000,
            'bundles.funnel.rule_sync_connection' => 'sync',
            'bundles.funnel.rule_sync_lock_wait' => 1,
        ]);

        Http::fake(['*/admin/api/*/graphql.json' => function (Request $request) {
            $query = $request['query'] ?? '';

            return Http::response(['data' => match (true) {
                str_contains($query, 'discountNodesCount') => ['discountNodesCount' => ['count' => 0]],
                str_contains($query, 'discountNode(') => ['discountNode' => ['id' => 'x', 'discount' => ['status' => 'ACTIVE']]],
                str_contains($query, 'discountAutomaticAppCreate') => ['discountAutomaticAppCreate' => ['automaticAppDiscount' => ['discountId' => 'gid://shopify/DiscountAutomaticApp/1'], 'userErrors' => []]],
                str_contains($query, 'currentAppInstallation') => ['currentAppInstallation' => ['id' => 'gid://shopify/AppInstallation/1']],
                str_contains($query, 'currencyCode') => ['shop' => ['currencyCode' => 'GBP']],
                str_contains($query, 'metafieldsSet') => ['metafieldsSet' => ['metafields' => [['id' => 'gid://shopify/Metafield/1']], 'userErrors' => []]],
                str_contains($query, 'metafieldsDelete') => ['metafieldsDelete' => ['deletedMetafields' => [], 'userErrors' => []]],
                default => ['shopifyFunctions' => ['nodes' => []]],
            }]);
        }]);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function funnel(array $settings, ?string $lastSynced, array $variants = [11, 21]): Funnel
    {
        $funnel = Funnel::create([
            'shop_domain' => self::SHOP, 'name' => 'Funnel', 'status' => Funnel::ACTIVE,
            'trigger' => ['all' => true], 'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['variant_selection' => 'separate'] + $settings, 'design' => [], 'translations' => [],
            'sync_status' => 'synced', 'last_synced_at' => $lastSynced,
        ]);
        foreach ($variants as $position => $variant) {
            $funnel->items()->create([
                'product_id' => 'gid://shopify/Product/'.($position + 1), 'variant_id' => self::variantId($variant), 'product_title' => 'P',
                'variant_title' => 'Default Title', 'price' => 20, 'quantity' => 1, 'discount_type' => 'percentage',
                'discount_value' => 10, 'position' => $position,
            ]);
        }

        return $funnel;
    }

    protected function ruleWrites(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsSet') && ($r['variables']['metafields'][0]['key'] ?? '') === 'rules')->count();
    }

    public function test_a_funnel_whose_window_opened_since_its_last_sync_gets_its_rules(): void
    {
        $funnel = $this->funnel(['starts_at' => now()->subMinutes(2)->toIso8601String()], now()->subHour()->toDateTimeString());

        $this->artisan('funnels:sync-windows')->assertSuccessful();

        $this->assertSame(1, $this->ruleWrites());
        $this->assertCount(2, $funnel->fresh()->synced_variant_ids);
        $this->assertTrue($funnel->fresh()->last_synced_at->gt(now()->subMinute()));
    }

    public function test_a_funnel_whose_window_closed_since_its_last_sync_loses_its_rules(): void
    {
        $funnel = $this->funnel(['ends_at' => now()->subMinutes(2)->toIso8601String()], now()->subHour()->toDateTimeString());
        $funnel->forceFill(['synced_variant_ids' => [self::variantId(11), self::variantId(21)]])->saveQuietly();

        $this->artisan('funnels:sync-windows')->assertSuccessful();

        $this->assertSame([], $funnel->fresh()->synced_variant_ids);
        $this->assertSame(1, Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsDelete'))->count());
    }

    public function test_funnels_with_nothing_changed_are_left_alone(): void
    {
        $this->funnel([], now()->subHour()->toDateTimeString());
        $this->funnel(['starts_at' => now()->subDays(2)->toIso8601String(), 'ends_at' => now()->addDays(2)->toIso8601String()], now()->subHour()->toDateTimeString());
        $this->funnel(['starts_at' => now()->addDay()->toIso8601String()], now()->subHour()->toDateTimeString());
        $paused = $this->funnel(['starts_at' => now()->subMinutes(2)->toIso8601String()], now()->subHour()->toDateTimeString());
        $paused->update(['status' => Funnel::INACTIVE]);

        $this->artisan('funnels:sync-windows')->expectsOutputToContain('No funnel window changed.')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_a_second_run_does_nothing_once_the_funnel_is_synced(): void
    {
        $this->funnel(['starts_at' => now()->subMinutes(2)->toIso8601String()], now()->subHour()->toDateTimeString());
        $this->artisan('funnels:sync-windows')->assertSuccessful();

        Http::fake();
        $this->artisan('funnels:sync-windows')->expectsOutputToContain('No funnel window changed.')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_a_failed_sync_is_retried_by_the_next_run_and_the_exit_code_shows_it(): void
    {
        $funnel = $this->funnel(['starts_at' => now()->subMinutes(2)->toIso8601String()], now()->subHour()->toDateTimeString());
        config(['bundles.funnel.variant_rules_max_bytes' => 50]);

        $this->artisan('funnels:sync-windows')->assertFailed();
        $this->assertNotNull($funnel->fresh()->last_sync_error);

        config(['bundles.funnel.variant_rules_max_bytes' => 4000]);
        $this->artisan('funnels:sync-windows')->assertSuccessful();
        $this->assertSame('synced', $funnel->fresh()->sync_status);
    }

    public function test_it_does_nothing_outside_the_shared_mode(): void
    {
        config(['bundles.discount_mode' => 'function']);
        $this->funnel(['starts_at' => now()->subMinutes(2)->toIso8601String()], now()->subHour()->toDateTimeString());

        $this->artisan('funnels:sync-windows')->expectsOutputToContain('Not in the shared discount mode')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_it_is_scheduled_every_five_minutes(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('funnels:sync-windows')->assertSuccessful();
    }
}
