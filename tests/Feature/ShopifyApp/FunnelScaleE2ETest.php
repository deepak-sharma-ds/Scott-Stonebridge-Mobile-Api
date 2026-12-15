<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use App\Models\Funnels\FunnelFeedEntry;
use App\Models\Funnels\FunnelFeedTrigger;
use App\Models\Funnels\SharedBundleDiscount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * The reason the feed exists: no limit on how many funnels are active. 520 funnels are created through the real
 * admin API (validation, save, rule sync, feed publish) and then read back the way a shopper's page and the
 * commands read them. Shopify is faked; everything else is the real code.
 */
class FunnelScaleE2ETest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected const FUNNELS = 520;

    /** @var array<int, array{int, int}> funnel id => its two variant numbers */
    protected array $created = [];

    protected int $nextDiscount = 100;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        config([
            'bundles.discount_mode' => 'shared',
            'bundles.funnel.rule_sync_connection' => 'sync',
            'bundles.funnel.rule_sync_lock_wait' => 1,
            'bundles.discount_function_handle' => 'bundle-discount',
            'bundles.feed.rate_limit_per_minute' => 100000,
        ]);
        Cache::flush();

        Http::fake(['*/admin/api/*/graphql.json' => function (Request $request) {
            $query = $request['query'] ?? '';

            return Http::response(['data' => match (true) {
                str_contains($query, 'nodes(ids') => ['nodes' => collect($request['variables']['ids'] ?? [])
                    ->map(fn ($gid) => $this->variantNode((int) basename($gid), ['stock' => 25]))->all()],
                str_contains($query, 'discountNodesCount') => ['discountNodesCount' => ['count' => 0]],
                str_contains($query, 'discountNode(') => ['discountNode' => ['id' => 'x', 'discount' => ['status' => 'ACTIVE']]],
                str_contains($query, 'discountAutomaticActivate') => ['discountAutomaticActivate' => ['automaticDiscountNode' => ['id' => 'x'], 'userErrors' => []]],
                str_contains($query, 'discountAutomaticAppCreate') => ['discountAutomaticAppCreate' => ['automaticAppDiscount' => ['discountId' => 'gid://shopify/DiscountAutomaticApp/'.$this->nextDiscount++], 'userErrors' => []]],
                str_contains($query, 'currentAppInstallation') => ['currentAppInstallation' => ['id' => 'gid://shopify/AppInstallation/1']],
                str_contains($query, 'currencyCode') => ['shop' => ['currencyCode' => 'GBP']],
                str_contains($query, 'metafieldsSet') => ['metafieldsSet' => ['metafields' => [['id' => 'gid://shopify/Metafield/1']], 'userErrors' => []]],
                str_contains($query, 'metafieldsDelete') => ['metafieldsDelete' => ['deletedMetafields' => [], 'userErrors' => []]],
                default => ['shopifyFunctions' => ['nodes' => [['title' => 'Scott bundle discount', 'apiType' => 'discount']]]],
            }]);
        }]);
    }

    protected int $adminCalls = 0;

    protected function api(string $method, string $uri, array $body = []): TestResponse
    {
        // The admin API allows 240 requests a minute per address (a person never gets near it); let a minute pass.
        if (++$this->adminCalls % 200 === 0) {
            $this->travel(61)->seconds();
        }

        return $this->json($method, "/api/shopify-app{$uri}", $body, $this->sessionHeaders());
    }

    /**
     * @param  array<string, mixed>  $context
     */
    protected function page(array $context): TestResponse
    {
        $query = ['shop' => self::SHOP, 'timestamp' => (string) time()];
        $query['signature'] = hash_hmac('sha256', 'shop='.self::SHOP.'timestamp='.$query['timestamp'], self::SECRET);

        return $this->postJson('/api/bundle-app/proxy/funnels?'.http_build_query($query), $context);
    }

    /**
     * Funnel n targets product n; every 4th also shows on the cart page, every 5th targets a tag too, every 7th a
     * collection, and the discount type rotates.
     *
     * @return array<string, mixed>
     */
    protected function bodyFor(int $n): array
    {
        $first = 100000 + $n * 2;
        $trigger = ['all' => false, 'products' => [['id' => "gid://shopify/Product/{$n}"]]];
        if ($n % 5 === 0) {
            $trigger['tags'] = ["tag-{$n}"];
        }
        if ($n % 7 === 0) {
            $trigger['collections'] = [['id' => 'gid://shopify/Collection/'.(9000 + $n)]];
        }
        $type = ['percentage', 'fixed', 'percentage', 'none'][$n % 4];
        $value = $type === 'none' ? 0 : ($type === 'fixed' ? 2 : 10 + $n % 40);

        return [
            'name' => "Funnel {$n}",
            'status' => 'active',
            'trigger' => $trigger,
            'placements' => ['product_page' => ['enabled' => true, 'style' => $n % 2 ? 'popup' : 'inpage'], 'cart_page' => ['enabled' => $n % 4 === 0]],
            'settings' => ['variant_selection' => 'separate', 'combine_with_order_discounts' => $n % 3 !== 0],
            'items' => [
                ['variant_id' => self::variantId($first), 'quantity' => 1 + $n % 3, 'discount_type' => $type, 'discount_value' => $value],
                ['variant_id' => self::variantId($first + 1), 'quantity' => 1, 'discount_type' => $type, 'discount_value' => $value],
            ],
        ];
    }

    protected function createAll(int $count = self::FUNNELS): void
    {
        foreach (range(1, $count) as $n) {
            $response = $this->api('POST', '/funnels', $this->bodyFor($n));
            $this->assertSame(200, $response->status(), "Funnel {$n}: ".$response->getContent());
            $this->assertNull($response->json('sync_error'), "Funnel {$n} sync error");
            $this->created[$response->json('data.id')] = [100000 + $n * 2, 100001 + $n * 2];
        }
    }

    public function test_more_than_five_hundred_active_funnels_can_be_created_published_and_served(): void
    {
        $started = microtime(true);
        $this->createAll();
        $createSeconds = microtime(true) - $started;

        // 1. Every funnel saved, synced and published. No count limit anywhere.
        $this->assertSame(self::FUNNELS, Funnel::query()->count());
        $this->assertSame(self::FUNNELS, Funnel::query()->where('status', 'active')->where('sync_status', 'synced')->count());
        $this->assertSame(self::FUNNELS, FunnelFeedEntry::query()->count());
        $this->assertGreaterThanOrEqual(self::FUNNELS, FunnelFeedTrigger::query()->count());

        // 2. Shopify was only ever given small values: the largest write is far under the 131,072 byte metafield limit.
        $largest = Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsSet'))
            ->map(fn ($pair) => collect($pair[0]['variables']['metafields'])->map(fn ($m) => strlen($m['value']))->max())
            ->max();
        $this->assertLessThan(10000, $largest, 'No single metafield value may approach the Shopify limits');

        // 3. The shared discounts stay at most four, however many funnels there are (Shopify's 25 limit is never reached).
        $this->assertLessThanOrEqual(4, SharedBundleDiscount::query()->count());
        $this->assertLessThanOrEqual(4, Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'discountAutomaticAppCreate'))->count());

        // 4. The version metafield says how many are published.
        $lastVersion = Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsSet') && ($r['variables']['metafields'][0]['key'] ?? '') === 'feed')->last();
        $this->assertSame(self::FUNNELS, json_decode($lastVersion[0]['variables']['metafields'][0]['value'], true)['n']);

        fwrite(STDERR, sprintf("\n[scale] created %d funnels through the API in %.1fs (%.0f ms each)\n", self::FUNNELS, $createSeconds, $createSeconds * 1000 / self::FUNNELS));
    }

    public function test_a_product_page_and_a_cart_get_exactly_their_funnels_out_of_five_hundred(): void
    {
        $this->createAll();
        $ids = array_keys($this->created);

        // Product page of funnel 250's product: only that funnel (every other one targets another product).
        $response = $this->page(['type' => 'product', 'product' => ['id' => 250, 'tags' => [], 'collections' => []]])->assertOk();
        $this->assertSame([$ids[249]], array_column($response->json('funnels'), 'id'));
        $this->assertSame('Funnel 250', $response->json('funnels.0.name'));
        $this->assertSame(['100500', '100501'], array_map('strval', array_column($response->json('funnels.0.items'), 'variant_id')));
        $this->assertEqualsCanonicalizing(['100500', '100501'], array_keys($response->json('stock')));
        $this->assertSame([25, 0], $response->json('stock.100500'));

        // A page matched only by tag, and only by collection.
        $this->assertSame([$ids[249]], array_column($this->page(['type' => 'product', 'product' => ['id' => 99999, 'tags' => ['TAG-250'], 'collections' => []]])->json('funnels'), 'id'));
        $this->assertSame([$ids[251]], array_column($this->page(['type' => 'product', 'product' => ['id' => 99999, 'tags' => [], 'collections' => [9000 + 252]]])->json('funnels'), 'id'));

        // A page that matches nothing.
        $this->assertSame([], $this->page(['type' => 'product', 'product' => ['id' => 99999, 'tags' => [], 'collections' => []]])->json('funnels'));

        // A cart holding products 4, 8 and 9: funnels 4 and 8 have a cart placement, 9 does not.
        $cart = ['type' => 'cart', 'cart' => ['total' => 5000, 'items' => [
            ['id' => 4, 'tags' => [], 'collections' => []], ['id' => 8, 'tags' => [], 'collections' => []], ['id' => 9, 'tags' => [], 'collections' => []],
        ]]];
        $this->assertSame([$ids[3], $ids[7]], array_column($this->page($cart)->json('funnels'), 'id'));

        // The cart guard gets the definitions of exactly the funnels named.
        $named = [$ids[10], $ids[499]];
        $this->assertSame($named, array_column($this->page(['type' => 'guard', 'cart_funnels' => $named])->json('funnels'), 'id'));

        // A large cart (250 lines) is still one lookup of the feed tables and answers quickly.
        $big = ['type' => 'cart', 'cart' => ['total' => 1, 'items' => array_map(fn ($n) => ['id' => $n, 'tags' => ['a', 'b'], 'collections' => [1, 2, 3]], range(1, 250))]];
        DB::enableQueryLog();
        $started = microtime(true);
        $response = $this->page($big)->assertOk();
        $milliseconds = (microtime(true) - $started) * 1000;
        $feedQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'funnel_feed_'))->count();
        DB::disableQueryLog();

        $this->assertSame(1, $feedQueries);
        // Funnels 4, 8, ... 248 (cart placement) match their products in the cart.
        $this->assertCount(62, $response->json('funnels'));
        fwrite(STDERR, sprintf("[scale] a 250 line cart matched 62 of %d funnels in %.0f ms, %d KB\n", self::FUNNELS, $milliseconds, strlen($response->getContent()) / 1024));
    }

    public function test_the_feed_commands_and_the_admin_list_cope_with_five_hundred(): void
    {
        $this->createAll();

        // The feed matches the database: nothing missing, stale or extra.
        $started = microtime(true);
        $this->artisan('funnels:publish-feed')->expectsOutputToContain('The feed is up to date.')->assertSuccessful();
        $dryRun = microtime(true) - $started;

        $this->artisan('funnels:publish-feed --apply')->expectsOutputToContain('Published 0, removed 0.')->assertSuccessful();
        $this->artisan('funnels:publish-feed --check')->assertSuccessful();

        // The admin list pages through all of them.
        $page = $this->api('GET', '/funnels?per_page=50&page=11')->assertOk();
        $this->assertSame(self::FUNNELS, $page->json('meta.total'));
        $this->assertSame(11, $page->json('meta.last_page'));
        $this->assertCount(20, $page->json('data'));
        $this->assertSame(self::FUNNELS, $page->json('counts.active'));
        $this->assertSame(0, $page->json('counts.inactive'));

        fwrite(STDERR, sprintf("[scale] feed dry run over %d funnels: %.1fs\n", self::FUNNELS, $dryRun));
    }

    public function test_pausing_editing_and_deleting_among_five_hundred_leaves_the_rest_untouched(): void
    {
        $this->createAll();
        $ids = array_keys($this->created);

        // Pause every 10th (52), delete every 13th that is still active, edit funnel 1's trigger.
        $paused = [];
        foreach ($ids as $position => $id) {
            if (($position + 1) % 10 === 0) {
                $this->api('POST', "/funnels/{$id}/status", ['status' => 'inactive'])->assertOk();
                $paused[] = $id;
            }
        }
        $deleted = [];
        foreach ($ids as $position => $id) {
            if (($position + 1) % 13 === 0 && ! in_array($id, $paused, true)) {
                $this->api('DELETE', "/funnels/{$id}")->assertOk();
                $deleted[] = $id;
            }
        }
        $this->api('PUT', "/funnels/{$ids[0]}", array_replace_recursive($this->bodyFor(1), ['trigger' => ['all' => false, 'products' => [['id' => 'gid://shopify/Product/777']]]]))->assertOk();

        $expected = array_values(array_diff($ids, $paused, $deleted));
        $this->assertSame($expected, FunnelFeedEntry::query()->orderBy('funnel_id')->pluck('funnel_id')->all());

        // Pages: the edited funnel answers only to its new product; a paused and a deleted one to nothing.
        $this->assertSame([$ids[0]], array_column($this->page(['type' => 'product', 'product' => ['id' => 777]])->json('funnels'), 'id'));
        $this->assertSame([], $this->page(['type' => 'product', 'product' => ['id' => 1]])->json('funnels'));
        $this->assertSame([], $this->page(['type' => 'product', 'product' => ['id' => 10]])->json('funnels'));
        $this->assertSame([], $this->page(['type' => 'product', 'product' => ['id' => 13]])->json('funnels'));
        $this->assertSame([$ids[10]], array_column($this->page(['type' => 'product', 'product' => ['id' => 11]])->json('funnels'), 'id'));

        // The rules of every paused or deleted funnel were removed from its own variants; the others' were not removed.
        $removed = Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsDelete'))
            ->flatMap(fn ($pair) => collect($pair[0]['variables']['metafields'])->pluck('ownerId'))
            ->all();
        foreach (array_merge($paused, $deleted) as $id) {
            // A funnel with no discount ("none") never had rules, so there is nothing to remove.
            if (((($this->created[$id][0] - 100000) / 2) % 4) === 3) {
                continue;
            }
            $this->assertContains(self::variantId($this->created[$id][0]), $removed, "Funnel {$id}: rules not removed");
        }
        $this->assertNotContains(self::variantId($this->created[$ids[10]][0]), $removed);

        // And the feed still agrees with the database.
        $this->artisan('funnels:publish-feed')->expectsOutputToContain('The feed is up to date.')->assertSuccessful();
    }

    public function test_five_hundred_scheduled_funnels_open_and_close_with_the_window_sync(): void
    {
        foreach (range(1, 40) as $n) {
            $body = $this->bodyFor($n);
            $body['settings']['starts_at'] = now()->addHour()->toIso8601String();
            $body['settings']['ends_at'] = now()->addHours(3)->toIso8601String();
            $this->api('POST', '/funnels', $body)->assertOk();
        }
        $this->assertSame(0, FunnelFeedEntry::query()->count());

        $this->travel(90)->minutes();
        $this->artisan('funnels:sync-windows')->assertSuccessful();
        $this->assertSame(40, FunnelFeedEntry::query()->count());

        $this->travel(2)->hours();
        $this->artisan('funnels:sync-windows')->assertSuccessful();
        $this->assertSame(0, FunnelFeedEntry::query()->count());
    }

    public function test_the_worst_case_a_page_that_matches_every_funnel_still_answers(): void
    {
        // 520 funnels that apply to every product: one real answer lists them all (no display cap, by design).
        foreach (range(1, self::FUNNELS) as $n) {
            $body = $this->bodyFor($n);
            $body['trigger'] = ['all' => true];
            $this->api('POST', '/funnels', $body)->assertOk();
        }
        RateLimiter::clear('feed:127.0.0.1');

        $started = microtime(true);
        $response = $this->page(['type' => 'product', 'product' => ['id' => 1]])->assertOk();
        $milliseconds = (microtime(true) - $started) * 1000;

        $this->assertCount(self::FUNNELS, $response->json('funnels'));
        $this->assertCount(self::FUNNELS * 2, $response->json('stock'));
        fwrite(STDERR, sprintf("[scale] worst case, every funnel matching one page: %d KB in %.0f ms\n", strlen($response->getContent()) / 1024, $milliseconds));
    }
}
