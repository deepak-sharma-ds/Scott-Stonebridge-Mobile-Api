<?php

namespace Tests\Feature\ShopifyApp;

use App\Jobs\Funnels\SyncFunnelRulesJob;
use App\Models\Funnels\Funnel;
use App\Models\Funnels\FunnelFeedEntry;
use App\Services\Bundles\ShopifyApiException;
use App\Services\Funnels\FunnelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * Writing the Variant Rules of the shared bundle discount (ADR 0032, ticket 04).
 */
class FunnelRuleSyncTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    /** Fail the nth rules `metafieldsSet` call (1-based), once. */
    protected ?int $failOnRuleSet = null;

    protected int $ruleSetCalls = 0;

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

        $byId = collect([
            $this->variantNode(11, ['product' => 1, 'variant' => 'S', 'price' => '10.00']),
            $this->variantNode(12, ['product' => 1, 'variant' => 'M', 'price' => '30.00']),
            $this->variantNode(13, ['product' => 1, 'variant' => 'L', 'price' => '50.00']),
            $this->variantNode(21, ['product' => 2, 'price' => '20.00']),
        ])->keyBy('id');

        Http::fake(['*/admin/api/*/graphql.json' => function (Request $request) use ($byId) {
            $query = $request['query'] ?? '';

            if (str_contains($query, 'metafieldsSet') && ($request['variables']['metafields'][0]['key'] ?? '') === 'rules') {
                $this->ruleSetCalls++;
                if ($this->failOnRuleSet === $this->ruleSetCalls) {
                    return Http::response(['data' => ['metafieldsSet' => ['metafields' => [], 'userErrors' => [['field' => ['metafields', '0'], 'message' => 'Boom']]]]]);
                }
            }

            return Http::response(['data' => match (true) {
                str_contains($query, 'discountNodesCount') => ['discountNodesCount' => ['count' => 0]],
                str_contains($query, 'discountNode(') => ['discountNode' => ['id' => 'gid://shopify/DiscountAutomaticNode/9', 'discount' => ['status' => 'ACTIVE']]],
                str_contains($query, 'nodes(ids') => ['nodes' => collect($request['variables']['ids'] ?? [])->map(fn ($id) => $byId->get($id))->all()],
                str_contains($query, 'currentAppInstallation') => ['currentAppInstallation' => ['id' => 'gid://shopify/AppInstallation/1']],
                str_contains($query, 'currencyCode') => ['shop' => ['currencyCode' => 'GBP']],
                str_contains($query, 'metafieldsSet') => ['metafieldsSet' => ['metafields' => [['id' => 'gid://shopify/Metafield/1']], 'userErrors' => []]],
                str_contains($query, 'discountAutomaticBasicCreate') => ['discountAutomaticBasicCreate' => ['automaticDiscountNode' => ['id' => 'gid://shopify/DiscountAutomaticNode/1'], 'userErrors' => []]],
                str_contains($query, 'metafieldsDelete') => ['metafieldsDelete' => ['deletedMetafields' => [], 'userErrors' => []]],
                str_contains($query, 'discountAutomaticAppCreate') => ['discountAutomaticAppCreate' => ['automaticAppDiscount' => ['discountId' => 'gid://shopify/DiscountAutomaticApp/9'], 'userErrors' => []]],
                default => ['discountAutomaticDelete' => ['deletedAutomaticDiscountId' => 'x', 'userErrors' => []]],
            }]);
        }]);
    }

    protected function api(string $method, string $uri, array $body = [])
    {
        return $this->json($method, "/api/shopify-app{$uri}", $body, $this->sessionHeaders());
    }

    protected function syncService(): FunnelSyncService
    {
        return app(FunnelSyncService::class);
    }

    protected function sent(string $needle): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', $needle))->count();
    }

    protected function sync(Funnel $funnel, string $operation = 'update'): void
    {
        $this->syncService()->sync($funnel->fresh('items'), $operation);
    }

    /**
     * An active funnel. Each row: [variant, product, quantity, type, value].
     *
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<string, mixed>  $attributes
     */
    protected function funnel(array $rows, array $attributes = []): Funnel
    {
        $funnel = Funnel::create($attributes + [
            'shop_domain' => self::SHOP, 'name' => 'Funnel', 'status' => Funnel::ACTIVE,
            'trigger' => ['all' => true], 'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['variant_selection' => 'separate'], 'design' => [], 'translations' => [],
        ]);
        $this->addItems($funnel, $rows);

        return $funnel->load('items');
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    protected function addItems(Funnel $funnel, array $rows): void
    {
        foreach ($rows as $position => $row) {
            [$variant, $product, $quantity, $type, $value] = $row + [2 => 1, 3 => 'percentage', 4 => 10];
            $funnel->items()->create([
                'product_id' => "gid://shopify/Product/{$product}", 'variant_id' => self::variantId($variant), 'product_title' => "Product {$product}",
                'variant_title' => 'Default Title', 'price' => 20, 'quantity' => $quantity, 'discount_type' => $type,
                'discount_value' => $value, 'position' => $position,
            ]);
        }
    }

    /**
     * The sync's Shopify calls in order: `rules` (a metafieldsSet of variant rules), `config` (the storefront
     * metafield), `delete` (rules removed).
     *
     * @return array<int, array{op: string, variants: array<int, string>, request: Request}>
     */
    protected function calls(): array
    {
        return Http::recorded()
            ->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsSet') || str_contains($r['query'] ?? '', 'metafieldsDelete'))
            ->map(function (Request $r) {
                $metafields = $r['variables']['metafields'];

                return [
                    'op' => str_contains($r['query'], 'metafieldsDelete') ? 'delete' : (($metafields[0]['key'] ?? '') === 'rules' ? 'rules' : 'feed'),
                    'variants' => array_column($metafields, 'ownerId'),
                    'request' => $r,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    protected function ops(): array
    {
        return array_column($this->calls(), 'op');
    }

    /**
     * The rule list written for each variant (the last write wins).
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    protected function written(): array
    {
        $written = [];
        foreach ($this->calls() as $call) {
            if ($call['op'] === 'rules') {
                foreach ($call['request']['variables']['metafields'] as $metafield) {
                    $written[$metafield['ownerId']] = json_decode($metafield['value'], true);
                }
            }
        }

        return $written;
    }

    /**
     * @return array<int, string>
     */
    protected function deleted(): array
    {
        return collect($this->calls())->where('op', 'delete')->flatMap(fn ($c) => $c['variants'])->values()->all();
    }

    /**
     * The funnels in the Storefront Feed.
     *
     * @return array<int, int>
     */
    protected function publishedFunnelIds(): array
    {
        return FunnelFeedEntry::query()->orderBy('funnel_id')->pluck('funnel_id')->all();
    }

    public function test_saving_an_active_funnel_writes_the_rules_and_publishes_the_config_last(): void
    {
        $id = $this->api('POST', '/funnels', [
            'name' => 'Crystal bundle', 'status' => 'active', 'trigger' => ['all' => true],
            'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['variant_selection' => 'separate'],
            'items' => [$this->offerItem(11, 1), $this->offerItem(12, 1), $this->offerItem(13, 1), $this->offerItem(21, 1)],
        ])->assertOk()->json('data.id');

        $funnel = Funnel::find($id);
        $this->assertSame(['rules', 'feed'], $this->ops());
        $this->assertCount(4, $this->calls()[0]['variants']);
        $this->assertEqualsCanonicalizing(
            [self::variantId(11), self::variantId(12), self::variantId(13), self::variantId(21)],
            $funnel->synced_variant_ids,
        );
        $this->assertSame('synced', $funnel->sync_status);
        $this->assertSame(1, $this->sent('discountAutomaticAppCreate'));
        $this->assertSame(0, $this->sent('discountAutomaticDelete') + $this->sent('discountAutomaticBasicCreate'));
        $this->assertSame([$id], $this->publishedFunnelIds());
        $this->assertSame($id, $this->written()[self::variantId(11)][0]['f']);
    }

    public function test_the_rules_are_written_in_batches_of_twenty_five(): void
    {
        $funnel = $this->funnel(collect(range(100, 129))->map(fn ($n) => [$n, ($n % 2) + 1])->all());

        $this->sync($funnel);

        $rules = collect($this->calls())->where('op', 'rules');
        $this->assertSame([25, 5], $rules->map(fn ($c) => count($c['variants']))->all());
        $this->assertSame('feed', last($this->ops()));
        $this->assertCount(30, $funnel->fresh()->synced_variant_ids);
    }

    public function test_a_variant_that_left_the_funnel_is_cleaned_up_and_a_shared_one_is_kept(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]]);
        $b = $this->funnel([[11, 1], [31, 3]]);
        $this->sync($a, 'create');
        $this->sync($b, 'create');
        Http::fake();

        // A drops variant 11 (still in B) and variant 21 (nobody else), and takes variant 41.
        $a->items()->delete();
        $this->addItems($a, [[31, 3], [41, 4]]);
        $this->sync($a);

        $written = $this->written();
        $this->assertEqualsCanonicalizing([$b->id, $a->id], array_column($written[self::variantId(31)], 'f'));
        $this->assertSame([$a->id], array_column($written[self::variantId(41)], 'f'));
        $this->assertSame([$b->id], array_column($written[self::variantId(11)], 'f'));
        $this->assertSame([self::variantId(21)], $this->deleted());
        $this->assertEqualsCanonicalizing([self::variantId(31), self::variantId(41)], $a->fresh()->synced_variant_ids);
    }

    public function test_pausing_a_funnel_removes_its_rule_and_keeps_the_other_funnels_rule(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]]);
        $b = $this->funnel([[11, 1], [31, 3]]);
        $this->sync($a, 'create');
        $this->sync($b, 'create');
        Http::fake();

        $a->update(['status' => Funnel::INACTIVE]);
        $this->sync($a, 'deactivate');

        $this->assertSame([$b->id], array_column($this->written()[self::variantId(11)], 'f'));
        $this->assertSame([self::variantId(21)], $this->deleted());
        $this->assertSame([], $a->fresh()->synced_variant_ids);
        $this->assertSame([$b->id], $this->publishedFunnelIds());
    }

    public function test_removing_a_funnel_takes_its_rules_off_its_variants_and_out_of_the_config(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]]);
        $b = $this->funnel([[11, 1], [31, 3]]);
        $this->sync($a, 'create');
        $this->sync($b, 'create');
        Http::fake();

        // The controller deletes the funnel after the sync, so it is still active while the rules are written.
        $this->syncService()->remove($a->fresh('items'));

        $this->assertSame([$b->id], array_column($this->written()[self::variantId(11)], 'f'));
        $this->assertSame([self::variantId(21)], $this->deleted());
        $this->assertSame([$b->id], $this->publishedFunnelIds());
        $this->assertSame([], $a->fresh()->synced_variant_ids);
    }

    public function test_deleting_a_funnel_through_the_api_removes_its_rules(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]]);
        $this->sync($a, 'create');
        Http::fake();

        $this->api('DELETE', "/funnels/{$a->id}")->assertOk();

        $this->assertEqualsCanonicalizing([self::variantId(11), self::variantId(21)], $this->deleted());
        $this->assertNull(Funnel::find($a->id));
    }

    public function test_deleting_a_funnel_that_has_rules_on_variants_removes_them_even_when_it_looks_like_a_draft(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]]);
        $this->sync($a, 'create');
        Funnel::query()->whereKey($a->id)->update(['published_at' => null]);
        Http::fake();

        $this->api('DELETE', "/funnels/{$a->id}")->assertOk();

        $this->assertEqualsCanonicalizing([self::variantId(11), self::variantId(21)], $this->deleted());
    }

    public function test_a_paused_funnel_leaves_the_feed_before_its_rules_come_off(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]]);
        $this->sync($a, 'create');
        $this->assertSame([$a->id], $this->publishedFunnelIds());
        Http::fake();

        $a->update(['status' => Funnel::INACTIVE]);
        $this->sync($a, 'deactivate');

        $this->assertSame([], $this->publishedFunnelIds());
        $this->assertSame(['feed', 'delete'], $this->ops());
    }

    public function test_a_removed_funnel_leaves_the_feed_before_its_rules_come_off(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]]);
        $this->sync($a, 'create');
        Http::fake();

        $this->syncService()->remove($a->fresh('items'));

        $this->assertSame([], $this->publishedFunnelIds());
        $this->assertSame(['feed', 'delete'], $this->ops());
    }

    public function test_an_activated_funnel_enters_the_feed_after_its_rules_are_written(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]], ['status' => Funnel::INACTIVE]);
        $this->sync($a, 'create');
        $this->assertSame([], $this->publishedFunnelIds());
        Http::fake();

        $a->update(['status' => Funnel::ACTIVE]);
        $this->sync($a, 'activate');

        $this->assertSame(['rules', 'feed'], $this->ops());
        $this->assertSame([$a->id], $this->publishedFunnelIds());
    }

    public function test_an_edited_funnel_replaces_its_entry_when_the_sync_succeeds(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]]);
        $this->sync($a, 'create');

        $a->update(['name' => 'Edited']);
        $this->sync($a, 'update');

        $this->assertSame(1, FunnelFeedEntry::query()->count());
        $this->assertSame('Edited', FunnelFeedEntry::query()->firstOrFail()->payload['name']);
    }

    public function test_a_failed_sync_hides_only_its_own_funnel(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]]);
        $b = $this->funnel([[12, 1], [31, 3]]);
        $this->sync($a, 'create');
        $this->sync($b, 'create');
        $this->assertSame([$a->id, $b->id], $this->publishedFunnelIds());

        $a->update(['name' => 'Edited']);
        $this->failOnRuleSet = $this->ruleSetCalls + 1;
        try {
            $this->sync($a, 'update');
            $this->fail('The write should have failed.');
        } catch (ShopifyApiException) {
            // expected
        }

        $this->assertSame([$b->id], $this->publishedFunnelIds());
        $this->assertSame('failed', $a->fresh()->sync_status);
    }

    public function test_renaming_a_published_funnel_refreshes_its_feed_entry_and_a_hidden_one_stays_hidden(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]]);
        $b = $this->funnel([[12, 1], [31, 3]]);
        $this->sync($a, 'create');
        $b->update(['status' => Funnel::INACTIVE]);
        Http::fake();

        $a->update(['name' => 'Renamed']);
        $b->update(['name' => 'Renamed too']);
        $this->syncService()->refreshFeedEntry($a->fresh());
        $this->syncService()->refreshFeedEntry($b->fresh());

        $this->assertSame('Renamed', FunnelFeedEntry::query()->where('funnel_id', $a->id)->firstOrFail()->payload['name']);
        $this->assertSame([$a->id], $this->publishedFunnelIds());
        $this->assertSame(['feed'], $this->ops());
    }

    public function test_with_a_queue_a_paused_or_deleted_funnel_leaves_the_feed_before_the_worker_runs(): void
    {
        $paused = $this->funnel([[11, 1], [21, 2]]);
        $deleted = $this->funnel([[12, 1], [31, 3]]);
        $this->sync($paused, 'create');
        $this->sync($deleted, 'create');
        $this->assertSame([$paused->id, $deleted->id], $this->publishedFunnelIds());

        config(['bundles.funnel.rule_sync_connection' => 'database']);
        Queue::fake();

        $paused->update(['status' => Funnel::INACTIVE]);
        $this->syncService()->sync($paused->fresh('items'), 'deactivate');
        $this->syncService()->remove($deleted->fresh('items'));

        $this->assertSame([], $this->publishedFunnelIds());
        Queue::assertPushed(SyncFunnelRulesJob::class, 2);
    }

    public function test_a_funnel_with_no_discount_is_published_without_rules(): void
    {
        $a = $this->funnel([[11, 1, 1, 'none', 0], [21, 2, 1, 'none', 0]]);

        $this->sync($a, 'create');

        $this->assertSame(['feed'], $this->ops());
        $this->assertSame([$a->id], $this->publishedFunnelIds());
    }

    public function test_syncs_of_the_same_shop_are_serialized_by_a_lock(): void
    {
        $funnel = $this->funnel([[11, 1], [21, 2]]);
        $lock = Cache::lock($this->syncService()->ruleLockName(), 30);
        $this->assertTrue($lock->get());

        try {
            $this->sync($funnel);
            $this->fail('The sync should not run while another one holds the lock.');
        } catch (ShopifyApiException $e) {
            $this->assertStringContainsString('Another funnel is syncing', $e->getMessage());
        }
        // Nothing was written; the funnel that could not be synced is marked failed and kept off the storefront.
        $this->assertSame(['feed'], $this->ops());
        $this->assertSame('failed', $funnel->fresh()->sync_status);

        $lock->release();
        $this->sync($funnel);

        $this->assertSame(['feed', 'rules', 'feed'], $this->ops());
        $this->assertSame([$funnel->id], $this->publishedFunnelIds());
    }

    public function test_a_failure_on_the_second_batch_keeps_the_first_marks_the_funnel_failed_and_a_retry_completes_it(): void
    {
        $funnel = $this->funnel(collect(range(100, 129))->map(fn ($n) => [$n, ($n % 2) + 1])->all());
        $this->failOnRuleSet = 2;

        try {
            $this->sync($funnel);
            $this->fail('The second batch should have failed.');
        } catch (ShopifyApiException $e) {
            $this->assertStringContainsString('Boom', $e->getMessage());
        }

        $failed = $funnel->fresh();
        $this->assertSame('failed', $failed->sync_status);
        $this->assertStringContainsString('Boom', $failed->last_sync_error);
        // The first batch went through, the second was refused, and the funnel was taken out of the feed (fail closed).
        $this->assertSame(['rules', 'rules', 'feed'], $this->ops());
        $this->assertSame([], $this->publishedFunnelIds());
        $this->assertCount(30, $failed->synced_variant_ids);

        $this->sync($funnel, 'resync');

        $this->assertSame(['rules', 'rules', 'feed', 'rules', 'rules', 'feed'], $this->ops());
        $this->assertSame([$funnel->id], $this->publishedFunnelIds());
        $this->assertCount(30, $this->written());
        $this->assertSame('synced', $funnel->fresh()->sync_status);
        $this->assertNull($funnel->fresh()->last_sync_error);
        $this->assertCount(30, $funnel->fresh()->synced_variant_ids);
    }

    public function test_a_variant_written_before_a_failure_is_cleaned_up_even_if_the_funnel_changed_meanwhile(): void
    {
        $funnel = $this->funnel([[11, 1], [21, 2]]);
        $this->failOnRuleSet = 1;

        try {
            $this->sync($funnel);
        } catch (ShopifyApiException) {
            // expected
        }

        // Nothing was confirmed written, but the funnel's variants are recorded as possibly written.
        $this->assertEqualsCanonicalizing([self::variantId(11), self::variantId(21)], $funnel->fresh()->synced_variant_ids);

        // The funnel drops variant 21 before the retry.
        $funnel->items()->where('variant_id', self::variantId(21))->delete();
        $funnel->items()->create([
            'product_id' => 'gid://shopify/Product/3', 'variant_id' => self::variantId(31), 'product_title' => 'Product 3',
            'variant_title' => 'Default Title', 'price' => 20, 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10, 'position' => 1,
        ]);
        Http::fake();
        $this->sync($funnel, 'resync');

        $this->assertSame([self::variantId(21)], $this->deleted());
        $this->assertEqualsCanonicalizing([self::variantId(11), self::variantId(31)], $funnel->fresh()->synced_variant_ids);
    }

    public function test_saving_a_paused_funnel_that_was_never_written_sends_no_delete(): void
    {
        $funnel = $this->funnel([[11, 1], [21, 2]], ['status' => Funnel::INACTIVE]);

        $this->sync($funnel, 'create');

        $this->assertSame(['feed'], $this->ops());
        $this->assertSame([], $funnel->fresh()->synced_variant_ids);
    }

    public function test_a_funnel_over_the_budget_fails_before_anything_is_written(): void
    {
        $funnel = $this->funnel([[11, 1], [21, 2]]);
        config(['bundles.funnel.variant_rules_max_bytes' => 100]);

        try {
            $this->sync($funnel);
            $this->fail('The budget should have stopped the sync.');
        } catch (ShopifyApiException $e) {
            $this->assertStringContainsString('over the 100 byte limit', $e->getMessage());
        }

        // Nothing was written; the funnel is hidden from the feed and the storefront is told.
        $this->assertSame(['feed'], $this->ops());
        $this->assertSame([], $this->publishedFunnelIds());
        $this->assertSame('failed', $funnel->fresh()->sync_status);
    }

    public function test_labels_use_the_shop_currency_in_every_funnels_list(): void
    {
        $a = $this->funnel([[11, 1, 2, 'fixed', 5.5], [21, 2]]);
        $b = $this->funnel([[11, 1, 2, 'fixed', 7], [31, 3]]);

        $this->sync($a, 'create');
        $this->sync($b, 'create');

        $labels = collect($this->written()[self::variantId(11)])->pluck('l', 'f')->all();
        $this->assertSame([$a->id => 'BUNDLE OFFER £5.50 OFF', $b->id => 'BUNDLE OFFER £7.00 OFF'], $labels);
    }

    public function test_a_queue_connection_returns_first_and_the_queued_job_does_the_same_work(): void
    {
        config(['bundles.funnel.rule_sync_connection' => 'database']);
        Queue::fake();
        $funnel = $this->funnel([[11, 1], [21, 2]]);

        $this->sync($funnel, 'update');

        Queue::assertPushed(SyncFunnelRulesJob::class, fn (SyncFunnelRulesJob $job) => $job->connection === 'database' && $job->funnelId === $funnel->id && $job->operation === 'update');
        $this->assertSame([], $this->ops());

        (new SyncFunnelRulesJob($funnel->id, 'update'))->handle($this->syncService());

        $this->assertSame(['rules', 'feed'], $this->ops());
    }

    public function test_the_job_ignores_a_funnel_that_no_longer_exists(): void
    {
        (new SyncFunnelRulesJob(99999, 'update'))->handle($this->syncService());

        $this->assertSame([], $this->ops());
    }

    public function test_resyncing_writes_rules_and_creates_or_deletes_no_discount(): void
    {
        $this->funnel([[11, 1], [21, 2]]);
        $this->funnel([[11, 1], [31, 3]]);

        $this->artisan('funnels:resync')->assertSuccessful();

        $this->assertSame(['rules', 'feed', 'rules', 'feed'], $this->ops());
        // Both funnels are of one class: one shared discount, no per-funnel discount created or deleted.
        $this->assertSame(1, $this->sent('discountAutomaticAppCreate'));
        $this->assertSame(0, $this->sent('discountAutomaticDelete') + $this->sent('discountAutomaticBasicCreate'));
    }

    public function test_a_failed_resume_puts_the_rules_back(): void
    {
        $id = $this->api('POST', '/funnels', [
            'name' => 'Crystal bundle', 'status' => 'inactive', 'trigger' => ['all' => true],
            'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['variant_selection' => 'separate'],
            'items' => [$this->offerItem(11, 1), $this->offerItem(21, 1)],
        ])->assertOk()->json('data.id');
        $this->ruleSetCalls = 0;
        $this->failOnRuleSet = 1;

        $this->api('POST', "/funnels/{$id}/status", ['status' => 'active'])->assertStatus(502);

        $funnel = Funnel::find($id);
        $this->assertSame(Funnel::INACTIVE, $funnel->status);
        // The rollback wrote the rules for the restored (paused) status: nothing stays on the variants.
        $this->assertEqualsCanonicalizing([self::variantId(11), self::variantId(21)], $this->deleted());
        $this->assertSame('synced', $funnel->sync_status);
    }

    public function test_a_duplicate_is_paused_and_writes_nothing(): void
    {
        $funnel = $this->funnel([[11, 1], [21, 2]]);

        $this->api('POST', "/funnels/{$funnel->id}/duplicate")->assertOk();

        $this->assertSame([], $this->ops());
    }

    public function test_the_function_and_native_modes_never_use_the_job(): void
    {
        Queue::fake();
        $funnel = $this->funnel([[11, 1], [21, 2]]);

        foreach (['function', 'native'] as $mode) {
            config(['bundles.discount_mode' => $mode]);
            $this->sync($funnel);
        }

        Queue::assertNothingPushed();
        $this->assertSame(0, Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsSet') && ($r['variables']['metafields'][0]['key'] ?? '') === 'rules')->count());
    }
}
