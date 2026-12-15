<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use App\Models\Funnels\SharedBundleDiscount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * The cutover from per-funnel discounts to the shared discounts (ADR 0032, ticket 06).
 */
class CutoverSharedDiscountCommandTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected int $activeCount = 10;

    protected ?string $deleteError = null;

    protected int $nextId = 500;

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
                str_contains($query, 'discountNodesCount') => ['discountNodesCount' => ['count' => $this->activeCount]],
                str_contains($query, 'discountNode(') => ['discountNode' => ['id' => 'x', 'discount' => ['status' => 'ACTIVE']]],
                str_contains($query, 'discountAutomaticDelete') => ['discountAutomaticDelete' => [
                    'deletedAutomaticDiscountId' => 'x',
                    'userErrors' => $this->deleteError ? [['field' => ['id'], 'message' => $this->deleteError]] : [],
                ]],
                str_contains($query, 'discountAutomaticAppCreate') => ['discountAutomaticAppCreate' => ['automaticAppDiscount' => ['discountId' => 'gid://shopify/DiscountAutomaticApp/'.$this->nextId++], 'userErrors' => []]],
                str_contains($query, 'currentAppInstallation') => ['currentAppInstallation' => ['id' => 'gid://shopify/AppInstallation/1']],
                str_contains($query, 'currencyCode') => ['shop' => ['currencyCode' => 'GBP']],
                str_contains($query, 'metafieldsSet') => ['metafieldsSet' => ['metafields' => [['id' => 'gid://shopify/Metafield/1']], 'userErrors' => []]],
                str_contains($query, 'metafieldsDelete') => ['metafieldsDelete' => ['deletedMetafields' => [], 'userErrors' => []]],
                default => ['shopifyFunctions' => ['nodes' => []]],
            }]);
        }]);
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows  [variant, product]
     * @param  array<string, mixed>  $attributes
     */
    protected function funnel(array $rows, array $attributes = []): Funnel
    {
        $funnel = Funnel::create($attributes + [
            'shop_domain' => self::SHOP, 'name' => 'Funnel', 'status' => Funnel::ACTIVE,
            'trigger' => ['all' => true], 'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['variant_selection' => 'separate'], 'design' => [], 'translations' => [],
            'discount_ids' => ['gid://shopify/DiscountAutomaticNode/'.random_int(1000, 999999)],
            'sync_status' => 'synced',
        ]);
        foreach ($rows as $position => [$variant, $product]) {
            $funnel->items()->create([
                'product_id' => "gid://shopify/Product/{$product}", 'variant_id' => self::variantId($variant), 'product_title' => "Product {$product}",
                'variant_title' => 'Default Title', 'price' => 20, 'quantity' => 1, 'discount_type' => 'percentage',
                'discount_value' => 10, 'position' => $position,
            ]);
        }

        return $funnel;
    }

    protected function sent(string $needle): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', $needle))->count();
    }

    protected function writes(): int
    {
        return $this->sent('discountAutomaticDelete') + $this->sent('discountAutomaticAppCreate') + $this->sent('metafieldsSet') + $this->sent('metafieldsDelete');
    }

    /**
     * @return array<int, string>
     */
    protected function deletedIds(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'discountAutomaticDelete'))
            ->map(fn ($pair) => $pair[0]['variables']['id'])->values()->all();
    }

    public function test_a_dry_run_reports_and_changes_nothing(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]]);
        $this->funnel([[11, 1], [31, 3]]);
        $before = $a->fresh()->discount_ids;

        $this->artisan('funnels:cutover-shared-discount')
            ->expectsOutputToContain('Dry run')
            ->expectsOutputToContain('Old per-funnel discounts to remove: 2')
            ->expectsOutputToContain('Shared discounts to create: 1 (')
            ->expectsOutputToContain('Variants to write: 3')
            ->expectsOutputToContain('It fits.')
            ->expectsOutputToContain('Nothing was changed')
            ->assertSuccessful();

        $this->assertSame(0, $this->writes());
        $this->assertSame($before, $a->fresh()->discount_ids);
        $this->assertSame(0, SharedBundleDiscount::count());
    }

    public function test_apply_removes_old_discounts_creates_the_shared_one_and_writes_every_funnels_rules(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]]);
        $b = $this->funnel([[11, 1], [31, 3]]);
        $old = array_merge($a->discount_ids, $b->discount_ids);

        $this->artisan('funnels:cutover-shared-discount', ['--apply' => true])
            ->expectsOutputToContain('Removed 2 old discount(s), synced 2 funnel(s), skipped 0, failed 0.')
            ->assertSuccessful();

        $this->assertEqualsCanonicalizing($old, $this->deletedIds());
        $this->assertSame([], $a->fresh()->discount_ids);
        $this->assertSame([], $b->fresh()->discount_ids);
        $this->assertSame(1, SharedBundleDiscount::count());
        $this->assertSame(1, $this->sent('discountAutomaticAppCreate'));
        $this->assertCount(2, $a->fresh()->synced_variant_ids);
        $this->assertSame('synced', $b->fresh()->sync_status);
    }

    public function test_a_funnel_over_the_budget_fails_and_the_others_succeed(): void
    {
        $big = $this->funnel([[11, 1], [21, 2]]);
        $ok = $this->funnel([[31, 3], [41, 4]]);
        config(['bundles.funnel.variant_rules_max_bytes' => 150]);
        $this->funnel([[11, 1], [61, 6]]);

        $this->artisan('funnels:cutover-shared-discount', ['--apply' => true])->assertFailed();

        $this->assertSame('failed', $big->fresh()->sync_status);
        $this->assertSame('synced', $ok->fresh()->sync_status);
        $this->assertNotNull($big->fresh()->last_sync_error);
    }

    public function test_with_no_free_slot_even_after_removal_nothing_is_deleted(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]]);
        $this->activeCount = 30;

        $this->artisan('funnels:cutover-shared-discount', ['--apply' => true])
            ->expectsOutputToContain('It does NOT fit.')
            ->assertFailed();

        $this->assertSame(0, $this->writes());
        $this->assertNotEmpty($a->fresh()->discount_ids);
    }

    public function test_apply_refuses_outside_the_shared_mode(): void
    {
        config(['bundles.discount_mode' => 'function']);
        $this->funnel([[11, 1], [21, 2]]);

        $this->artisan('funnels:cutover-shared-discount', ['--apply' => true])
            ->expectsOutputToContain('Set BUNDLE_DISCOUNT_MODE=shared first')
            ->assertFailed();

        $this->assertSame(0, $this->writes());
    }

    public function test_the_second_run_does_nothing_and_a_rerun_retries_only_the_failed_funnel(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]]);
        $this->artisan('funnels:cutover-shared-discount', ['--apply' => true])->assertSuccessful();

        Http::fake();
        $this->artisan('funnels:cutover-shared-discount', ['--apply' => true])
            ->expectsOutputToContain('skipped 1')
            ->assertSuccessful();
        Http::assertNothingSent();

        $a->forceFill(['sync_status' => 'failed'])->saveQuietly();
        $this->artisan('funnels:cutover-shared-discount', ['--apply' => true])
            ->expectsOutputToContain('synced 1')
            ->assertSuccessful();
        $this->assertSame('synced', $a->fresh()->sync_status);
    }

    public function test_the_shop_option_limits_the_work_to_that_shop(): void
    {
        $mine = $this->funnel([[11, 1], [21, 2]]);
        $other = $this->funnel([[31, 3], [41, 4]], ['shop_domain' => 'other.myshopify.com']);

        $this->artisan('funnels:cutover-shared-discount', ['--apply' => true])->assertSuccessful();

        $this->assertSame([], $mine->fresh()->discount_ids);
        $this->assertNotEmpty($other->fresh()->discount_ids);
        $this->assertNotContains($other->discount_ids[0], $this->deletedIds());
    }

    public function test_only_recorded_discounts_are_deleted_and_an_already_deleted_one_is_fine(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]], ['discount_ids' => ['gid://shopify/DiscountAutomaticNode/1', 'gid://shopify/DiscountAutomaticNode/2']]);
        $this->deleteError = 'Discount does not exist';

        $this->artisan('funnels:cutover-shared-discount', ['--apply' => true])->assertSuccessful();

        $this->assertSame(['gid://shopify/DiscountAutomaticNode/1', 'gid://shopify/DiscountAutomaticNode/2'], $this->deletedIds());
        $this->assertSame([], $a->fresh()->discount_ids);
    }

    public function test_a_paused_funnel_loses_its_old_discount_and_gets_no_rules_or_shared_discount(): void
    {
        $paused = $this->funnel([[11, 1], [21, 2]], ['status' => Funnel::INACTIVE]);

        $this->artisan('funnels:cutover-shared-discount', ['--apply' => true])->assertSuccessful();

        $this->assertSame([], $paused->fresh()->discount_ids);
        $this->assertSame(0, $this->sent('discountAutomaticAppCreate'));
        $this->assertSame(0, $this->sent('metafieldsSet'));
        $this->assertSame(0, SharedBundleDiscount::count());
    }
}
