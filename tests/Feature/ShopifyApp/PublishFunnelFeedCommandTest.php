<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use App\Models\Funnels\FunnelFeedEntry;
use App\Models\Funnels\FunnelFeedTrigger;
use App\Services\Funnels\FeedPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * funnels:publish-feed: the cutover to the Storefront Feed and the hourly drift check (ADR 0033, ticket 06).
 */
class PublishFunnelFeedCommandTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected bool $legacyConfigOnShop = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();

        Http::fake(['*/admin/api/*/graphql.json' => function (Request $request) {
            $query = $request['query'] ?? '';

            return Http::response(['data' => match (true) {
                str_contains($query, 'metafield(namespace') => ['currentAppInstallation' => ['metafield' => $this->legacyConfigOnShop ? ['id' => 'gid://shopify/Metafield/9'] : null]],
                str_contains($query, 'metafieldsDelete') => $this->deleted(),
                str_contains($query, 'currentAppInstallation') => ['currentAppInstallation' => ['id' => 'gid://shopify/AppInstallation/1']],
                default => ['metafieldsSet' => ['metafields' => [], 'userErrors' => []]],
            }]);
        }]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function deleted(): array
    {
        $this->legacyConfigOnShop = false;

        return ['metafieldsDelete' => ['deletedMetafields' => [['key' => 'config']], 'userErrors' => []]];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function funnel(array $attributes = []): Funnel
    {
        $funnel = Funnel::create($attributes + [
            'shop_domain' => self::SHOP, 'name' => 'Funnel', 'status' => Funnel::ACTIVE, 'sync_status' => 'synced',
            'trigger' => ['all' => false, 'tags' => ['a']], 'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['variant_selection' => 'separate'], 'design' => [], 'translations' => [],
        ]);
        foreach ([1, 2] as $n) {
            $funnel->items()->create([
                'product_id' => "gid://shopify/Product/{$n}", 'variant_id' => self::variantId($n * 10 + 1), 'product_title' => "Product {$n}",
                'variant_title' => 'Default Title', 'price' => 20, 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10, 'position' => $n,
            ]);
        }

        return $funnel->load('items');
    }

    protected function feed(): FeedPublisher
    {
        return app(FeedPublisher::class);
    }

    protected function writes(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsSet') || str_contains($r['query'] ?? '', 'metafieldsDelete'))->count();
    }

    /**
     * @return array<int, int>
     */
    protected function published(): array
    {
        return FunnelFeedEntry::query()->orderBy('funnel_id')->pluck('funnel_id')->all();
    }

    public function test_the_dry_run_lists_the_differences_and_changes_nothing(): void
    {
        $missing = $this->funnel();
        $stale = $this->funnel();
        $extra = $this->funnel(['status' => Funnel::INACTIVE]);
        $this->feed()->publish($stale);
        $this->feed()->publish($extra);
        $stale->update(['name' => 'Renamed']);

        $this->artisan('funnels:publish-feed')
            ->expectsOutputToContain("Missing from the feed: {$missing->id}")
            ->expectsOutputToContain("Out of date: {$stale->id}")
            ->expectsOutputToContain("Should not be in the feed: {$extra->id}")
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        $this->assertSame([$stale->id, $extra->id], $this->published());
        $this->assertSame(0, $this->writes());
    }

    public function test_apply_repairs_the_feed_writes_the_version_and_removes_the_old_config(): void
    {
        $missing = $this->funnel();
        $stale = $this->funnel();
        $extra = $this->funnel(['status' => Funnel::INACTIVE]);
        $this->feed()->publish($stale);
        $this->feed()->publish($extra);
        $stale->update(['name' => 'Renamed']);

        $this->artisan('funnels:publish-feed --apply')->expectsOutputToContain('removed the old config metafield')->assertSuccessful();

        $this->assertSame([$missing->id, $stale->id], $this->published());
        $this->assertSame('Renamed', FunnelFeedEntry::query()->where('funnel_id', $stale->id)->firstOrFail()->payload['name']);
        Http::assertSent(fn (Request $r) => str_contains($r['query'], 'metafieldsSet') && str_contains($r['variables']['metafields'][0]['value'], '"n":2'));
        Http::assertSent(fn (Request $r) => str_contains($r['query'], 'metafieldsDelete') && $r['variables']['metafields'][0]['key'] === 'config');
    }

    public function test_running_apply_twice_changes_nothing_the_second_time(): void
    {
        $this->funnel();
        $this->artisan('funnels:publish-feed --apply')->assertSuccessful();
        $writes = $this->writes();

        $this->artisan('funnels:publish-feed --apply')->expectsOutputToContain('Published 0, removed 0.')->assertSuccessful();

        $this->assertSame($writes, $this->writes());
    }

    public function test_an_active_funnel_with_a_failed_sync_is_not_published_and_is_reported(): void
    {
        $good = $this->funnel();
        $bad = $this->funnel(['name' => 'Broken', 'sync_status' => 'failed', 'last_sync_error' => 'Over the budget']);

        $this->artisan('funnels:publish-feed --apply')
            ->expectsOutputToContain("funnel {$bad->id} \"Broken\" - Over the budget")
            ->assertFailed();

        $this->assertSame([$good->id], $this->published());
    }

    public function test_a_failed_funnel_that_is_in_the_feed_is_removed(): void
    {
        $bad = $this->funnel(['sync_status' => 'failed']);
        $this->feed()->publish($bad);

        $this->artisan('funnels:publish-feed --apply')->assertFailed();

        $this->assertSame([], $this->published());
    }

    public function test_an_entry_with_a_changed_trigger_is_out_of_date(): void
    {
        $funnel = $this->funnel();
        $this->feed()->publish($funnel);
        FunnelFeedTrigger::query()->where('funnel_id', $funnel->id)->delete();

        $this->artisan('funnels:publish-feed')->expectsOutputToContain("Out of date: {$funnel->id}")->assertSuccessful();
    }

    public function test_the_drift_check_repairs_a_missing_entry_and_an_extra_one_and_logs_it(): void
    {
        $deleted = $this->funnel();
        $paused = $this->funnel(['status' => Funnel::INACTIVE]);
        $this->feed()->publish($deleted);
        $this->feed()->publish($paused);
        FunnelFeedEntry::query()->where('funnel_id', $deleted->id)->delete();
        Log::spy();

        $this->artisan('funnels:publish-feed --check')->assertSuccessful();

        $this->assertSame([$deleted->id], $this->published());
        Log::shouldHaveReceived('warning')->once();
        Http::assertNotSent(fn (Request $r) => str_contains($r['query'], 'metafieldsDelete'));
    }

    public function test_the_drift_check_is_silent_and_writes_nothing_when_the_feed_is_true(): void
    {
        $this->feed()->publish($this->funnel());
        Log::spy();

        $this->artisan('funnels:publish-feed --check')->assertSuccessful();

        Log::shouldNotHaveReceived('warning');
        $this->assertSame(0, $this->writes());
    }

    public function test_an_entry_whose_payload_keys_came_back_in_another_order_is_not_out_of_date(): void
    {
        $funnel = $this->funnel();
        $this->feed()->publish($funnel);
        $entry = FunnelFeedEntry::query()->firstOrFail();
        // A JSON column may return an object's keys in any order (MySQL sorts them).
        $reordered = array_reverse($entry->payload, true);
        $reordered['settings'] = array_reverse($reordered['settings'], true);
        FunnelFeedEntry::query()->whereKey($entry->id)->update(['payload' => json_encode($reordered)]);

        $this->artisan('funnels:publish-feed')->expectsOutputToContain('Out of date: none')->assertSuccessful();
    }

    public function test_a_funnel_that_is_mid_sync_keeps_its_entry_and_is_not_reported(): void
    {
        $funnel = $this->funnel();
        $this->feed()->publish($funnel);
        $funnel->update(['sync_status' => 'pending']);

        $this->artisan('funnels:publish-feed --apply')->expectsOutputToContain('Should not be in the feed: none')->assertSuccessful();

        $this->assertSame([$funnel->id], $this->published());
    }

    public function test_other_shops_are_left_alone(): void
    {
        $other = $this->funnel(['shop_domain' => 'other.myshopify.com']);
        $this->feed()->publish($other);

        $this->artisan('funnels:publish-feed --apply')->assertSuccessful();

        $this->assertSame([$other->id], $this->published());
    }

    public function test_the_drift_check_is_scheduled_hourly(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('php artisan funnels:publish-feed --check')->assertSuccessful();
    }

    public function test_the_old_config_write_is_gone_from_the_application_code(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $this->assertStringNotContainsString('publishConfig', (string) file_get_contents($file->getPathname()), $file->getPathname());
        }
    }
}
