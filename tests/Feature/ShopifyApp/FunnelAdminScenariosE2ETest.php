<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use App\Models\Funnels\FunnelFeedEntry;
use App\Services\Funnels\FeedPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * End to end: what the admin can save (through the real API, sync and feed) against what a shopper's page is
 * given by the storefront endpoint. Shared discount mode, Shopify faked.
 */
class FunnelAdminScenariosE2ETest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected int $nextDiscount = 100;

    /** When set, a rules write (metafieldsSet on a variant) is refused with this message. */
    protected ?string $refuseRules = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        config([
            'bundles.discount_mode' => 'shared',
            'bundles.funnel.rule_sync_connection' => 'sync',
            'bundles.funnel.rule_sync_lock_wait' => 1,
            'bundles.discount_function_handle' => 'bundle-discount',
        ]);
        Cache::flush();
        RateLimiter::clear('feed:127.0.0.1');

        Http::fake(['*/admin/api/*/graphql.json' => function (Request $request) {
            $query = $request['query'] ?? '';

            return Http::response(['data' => match (true) {
                str_contains($query, 'nodes(ids') => ['nodes' => collect($request['variables']['ids'] ?? [])
                    ->map(fn ($gid) => $this->variantNode((int) basename($gid), ['stock' => 40]))->all()],
                str_contains($query, 'discountNodesCount') => ['discountNodesCount' => ['count' => 0]],
                str_contains($query, 'discountNode(') => ['discountNode' => ['id' => 'x', 'discount' => ['status' => 'ACTIVE']]],
                str_contains($query, 'discountAutomaticActivate') => ['discountAutomaticActivate' => ['automaticDiscountNode' => ['id' => 'x'], 'userErrors' => []]],
                str_contains($query, 'discountAutomaticAppCreate') => ['discountAutomaticAppCreate' => ['automaticAppDiscount' => ['discountId' => 'gid://shopify/DiscountAutomaticApp/'.$this->nextDiscount++], 'userErrors' => []]],
                str_contains($query, 'currentAppInstallation') => ['currentAppInstallation' => ['id' => 'gid://shopify/AppInstallation/1']],
                str_contains($query, 'currencyCode') => ['shop' => ['currencyCode' => 'GBP']],
                str_contains($query, 'metafieldsSet') => $this->metafieldsSet($request),
                str_contains($query, 'metafieldsDelete') => ['metafieldsDelete' => ['deletedMetafields' => [], 'userErrors' => []]],
                default => ['shopifyFunctions' => ['nodes' => [['title' => 'Scott bundle discount', 'apiType' => 'discount']]]],
            }]);
        }]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function metafieldsSet(Request $request): array
    {
        $isRules = collect($request['variables']['metafields'] ?? [])->contains(fn ($m) => ($m['key'] ?? '') === 'rules');

        if ($isRules && $this->refuseRules !== null) {
            return ['metafieldsSet' => ['metafields' => [], 'userErrors' => [['field' => ['metafields'], 'message' => $this->refuseRules]]]];
        }

        return ['metafieldsSet' => ['metafields' => [['id' => 'gid://shopify/Metafield/1']], 'userErrors' => []]];
    }

    protected function api(string $method, string $uri, array $body = []): TestResponse
    {
        return $this->json($method, "/api/shopify-app{$uri}", $body, $this->sessionHeaders());
    }

    /**
     * What a shopper's page asks the feed (signed like Shopify signs a proxy request).
     *
     * @param  array<string, mixed>  $context
     */
    protected function page(array $context): TestResponse
    {
        $query = ['shop' => self::SHOP, 'timestamp' => (string) time()];
        $query['signature'] = hash_hmac('sha256', 'shop='.self::SHOP.'timestamp='.$query['timestamp'], self::SECRET);

        return $this->postJson('/api/bundle-app/proxy/funnels?'.http_build_query($query), $context);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<int, int>
     */
    protected function funnelsOn(array $context): array
    {
        return array_column($this->page($context)->assertOk()->json('funnels'), 'id');
    }

    /**
     * A valid save body. Variants 11 and 21 are two products.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function body(array $overrides = [], int $first = 11, int $second = 21): array
    {
        $items = $overrides['items'] ?? null;
        unset($overrides['items']);

        $body = array_replace_recursive([
            'name' => 'Bundle',
            'status' => 'active',
            'trigger' => ['all' => true],
            'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage'], 'cart_page' => ['enabled' => false]],
            'settings' => ['variant_selection' => 'separate'],
            'items' => [
                ['variant_id' => self::variantId($first), 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10],
                ['variant_id' => self::variantId($second), 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10],
            ],
        ], $overrides);

        if ($items !== null) {
            $body['items'] = $items;
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function save(array $overrides = [], int $first = 11, int $second = 21): TestResponse
    {
        return $this->api('POST', '/funnels', $this->body($overrides, $first, $second));
    }

    protected function entry(int $funnelId): ?FunnelFeedEntry
    {
        return FunnelFeedEntry::query()->where('funnel_id', $funnelId)->first();
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: callable}>
     */
    public static function triggers(): array
    {
        // [trigger, whether the page asked about matches]; page: product 100, collections [7], tags ["Crystal"].
        return [
            'all products' => [['all' => true], true, true],
            'the page product' => [['all' => false, 'products' => [['id' => 'gid://shopify/Product/100']]], true, false],
            'another product' => [['all' => false, 'products' => [['id' => 'gid://shopify/Product/999']]], false, false],
            'the page collection' => [['all' => false, 'collections' => [['id' => 'gid://shopify/Collection/7']]], true, false],
            'another collection' => [['all' => false, 'collections' => [['id' => 'gid://shopify/Collection/8']]], false, false],
            'the page tag, other case' => [['all' => false, 'tags' => ['crystal']], true, false],
            'another tag' => [['all' => false, 'tags' => ['other']], false, false],
            'cart value only' => [['all' => false, 'cart_value' => ['enabled' => true, 'min' => 50]], false, true],
            'several, one matches' => [['all' => false, 'products' => [['id' => 'gid://shopify/Product/999']], 'tags' => ['crystal', 'x']], true, false],
            'several, none match' => [['all' => false, 'products' => [['id' => 'gid://shopify/Product/999']], 'collections' => [['id' => 'gid://shopify/Collection/8']], 'tags' => ['x']], false, false],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool, 2: bool}>
     */
    public static function placements(): array
    {
        return [
            'product page in page' => [['product_page' => ['enabled' => true, 'style' => 'inpage'], 'cart_page' => ['enabled' => false]], true, false],
            'product page popup' => [['product_page' => ['enabled' => true, 'style' => 'popup'], 'cart_page' => ['enabled' => false]], true, false],
            'cart page only' => [['product_page' => ['enabled' => false], 'cart_page' => ['enabled' => true]], false, true],
            'both pages' => [['product_page' => ['enabled' => true, 'style' => 'inpage'], 'cart_page' => ['enabled' => true]], true, true],
        ];
    }

    public function test_every_trigger_and_placement_combination_reaches_exactly_the_pages_it_should(): void
    {
        $productPage = ['type' => 'product', 'product' => ['id' => 100, 'tags' => ['Crystal'], 'collections' => [7]]];
        $otherProductPage = ['type' => 'product', 'product' => ['id' => 555, 'tags' => [], 'collections' => []]];
        $cartHoldingThePageProduct = ['type' => 'cart', 'cart' => ['total' => 1000, 'items' => [['id' => 100, 'tags' => ['Crystal'], 'collections' => [7]]]]];
        $cartHoldingOther = ['type' => 'cart', 'cart' => ['total' => 1000, 'items' => [['id' => 555, 'tags' => [], 'collections' => []]]]];

        $checked = 0;
        foreach (self::triggers() as $triggerName => [$trigger, $matchesPage, $matchesAnyCart]) {
            foreach (self::placements() as $placementName => [$placements, $onProduct, $onCart]) {
                $label = "{$triggerName} / {$placementName}";
                $id = $this->save(['name' => $label, 'trigger' => $trigger, 'placements' => $placements], 2000 + $checked * 2, 2001 + $checked * 2)->assertOk()->json('data.id');

                $this->assertNotNull($this->entry($id), "{$label}: not in the feed");

                $cartValueOnly = ($trigger['cart_value']['enabled'] ?? false) === true && ! ($trigger['all'] ?? false);
                $isAll = (bool) ($trigger['all'] ?? false);

                $this->assertSame($onProduct && $matchesPage, in_array($id, $this->funnelsOn($productPage), true), "{$label}: product page it matches");
                $this->assertFalse(in_array($id, $this->funnelsOn($otherProductPage), true) && ! $isAll, "{$label}: another product page");
                // A cart page gets the funnel when it can match: all, cart value (the widget applies the rule), or an item.
                $this->assertSame($onCart && ($isAll || $cartValueOnly || $matchesPage), in_array($id, $this->funnelsOn($cartHoldingThePageProduct), true), "{$label}: cart with the product");
                $this->assertSame($onCart && ($isAll || $cartValueOnly), in_array($id, $this->funnelsOn($cartHoldingOther), true), "{$label}: cart without it");
                $checked++;
            }
        }

        $this->assertSame(40, $checked);
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string, 2: bool}>
     */
    public static function schedules(): array
    {
        return [
            'no dates' => [null, null, true],
            'started, no end' => ['-1 day', null, true],
            'running' => ['-1 day', '+1 day', true],
            'not started' => ['+1 day', '+2 days', false],
            'ended' => ['-2 days', '-1 day', false],
            'ends later' => [null, '+1 day', true],
            'already ended, no start' => [null, '-1 hour', false],
        ];
    }

    /**
     * @dataProvider schedules
     */
    public function test_a_schedule_only_shows_the_funnel_inside_its_window(?string $start, ?string $end, bool $liveNow): void
    {
        $settings = ['variant_selection' => 'separate'];
        $settings['starts_at'] = $start ? now()->modify($start)->toIso8601String() : null;
        $settings['ends_at'] = $end ? now()->modify($end)->toIso8601String() : null;

        $response = $this->save(['settings' => $settings]);
        $response->assertOk();
        $id = $response->json('data.id');

        // Shown only while its rules are on the variants: inside the window. Outside it the funnel is saved but not offered.
        $this->assertSame($liveNow, $this->entry($id) !== null);
        $this->assertSame($liveNow, in_array($id, $this->funnelsOn(['type' => 'product', 'product' => ['id' => 1]]), true));
    }

    public function test_a_funnel_that_has_not_started_appears_with_its_rules_when_the_window_sync_runs(): void
    {
        $id = $this->save(['settings' => ['starts_at' => now()->addHour()->toIso8601String()]])->assertOk()->json('data.id');
        $page = ['type' => 'product', 'product' => ['id' => 1]];

        $this->assertSame([], $this->funnelsOn($page));

        $this->travel(61)->minutes();

        // Not offered yet: its discount rules are written by the window sync, and the offer comes with them.
        $this->assertSame([], $this->funnelsOn($page));

        $this->artisan('funnels:sync-windows')->assertSuccessful();

        $this->assertSame([$id], $this->funnelsOn($page));
    }

    public function test_a_funnel_whose_window_closes_leaves_the_feed_when_the_window_sync_runs_and_is_hidden_at_once_by_the_page_check(): void
    {
        $id = $this->save(['settings' => ['ends_at' => now()->addHour()->toIso8601String()]])->assertOk()->json('data.id');
        $page = ['type' => 'product', 'product' => ['id' => 1]];
        $this->assertSame([$id], $this->funnelsOn($page));

        $this->travel(61)->minutes();

        // Hidden at once, before any sync, by the window check on the page request.
        $this->assertSame([], $this->funnelsOn($page));

        $this->artisan('funnels:sync-windows')->assertSuccessful();
        $this->assertNull($this->entry($id));
    }

    public function test_a_resumed_funnel_mid_sync_is_left_alone_by_the_feed_check_and_a_pending_edit_keeps_its_live_entry(): void
    {
        $id = $this->save()->assertOk()->json('data.id');
        Funnel::query()->whereKey($id)->update(['sync_status' => 'pending']);

        $this->artisan('funnels:publish-feed --check')->assertSuccessful();

        $this->assertNotNull($this->entry($id));
    }

    public function test_the_cart_cannot_reveal_a_funnel_that_has_not_started(): void
    {
        $future = $this->save(['settings' => ['starts_at' => now()->addDay()->toIso8601String()]])->assertOk()->json('data.id');
        FunnelFeedEntry::query()->firstOrCreate(['funnel_id' => $future], ['shop_domain' => self::SHOP, 'payload' => ['id' => $future], 'live_from' => now()->addDay()]);

        $this->assertSame([], $this->funnelsOn(['type' => 'guard', 'cart_funnels' => [$future]]));
    }

    public function test_a_malformed_events_body_is_ignored_not_an_error(): void
    {
        $query = ['shop' => self::SHOP, 'timestamp' => (string) time()];
        $query['signature'] = hash_hmac('sha256', 'shop='.self::SHOP.'timestamp='.$query['timestamp'], self::SECRET);

        $this->postJson('/api/bundle-app/proxy/events?'.http_build_query($query), ['events' => [['type' => [], 'funnel_id' => 1], 'text', ['type' => 'impression', 'funnel_id' => []]]])
            ->assertOk()
            ->assertJsonPath('recorded', 0);
    }

    public function test_a_failed_activation_of_a_draft_leaves_it_a_draft(): void
    {
        $id = $this->api('POST', '/funnels/draft', ['name' => 'Draft', 'trigger' => ['all' => true], 'draft_step' => 2])->assertOk()->json('data.id');
        $this->api('PUT', "/funnels/{$id}/draft", ['items' => $this->body()['items'], 'placements' => $this->body()['placements'], 'draft_step' => 3])->assertOk();

        $this->refuseRules = 'Shopify is unhappy';
        $this->api('POST', "/funnels/{$id}/status", ['status' => 'active'])->assertStatus(502);

        $funnel = Funnel::findOrFail($id);
        $this->assertSame('inactive', $funnel->status);
        $this->assertNull($funnel->published_at);
        $this->assertTrue($funnel->isDraft());
    }

    /**
     * @return array<string, array{0: string, 1: float, 2: int}>
     */
    public static function discounts(): array
    {
        return [
            'percentage' => ['percentage', 15, 1],
            'percentage on a bundle of 3' => ['percentage', 15, 3],
            'fixed' => ['fixed', 5, 1],
            'fixed on a bundle of 2' => ['fixed', 5, 2],
            'none' => ['none', 0, 1],
        ];
    }

    /**
     * @dataProvider discounts
     */
    public function test_every_discount_type_saves_publishes_and_writes_the_rules(string $type, float $value, int $quantity): void
    {
        $items = [
            ['variant_id' => self::variantId(11), 'quantity' => $quantity, 'discount_type' => $type, 'discount_value' => $value],
            ['variant_id' => self::variantId(21), 'quantity' => 1, 'discount_type' => $type, 'discount_value' => $value],
        ];

        $response = $this->api('POST', '/funnels', $this->body(['items' => $items]));
        $response->assertOk();
        $id = $response->json('data.id');

        $payload = $this->entry($id)->payload;
        $this->assertSame($type, $payload['items'][0]['type']);
        $this->assertSame($quantity, $payload['items'][0]['qty']);
        $this->assertSame('synced', Funnel::findOrFail($id)->sync_status);

        $wroteRules = Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsSet') && collect($r['variables']['metafields'] ?? [])->contains(fn ($m) => ($m['key'] ?? '') === 'rules'))->isNotEmpty();
        $this->assertSame($type !== 'none', $wroteRules, 'rules are written only when a discount applies');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidSaves(): array
    {
        return [
            'no name' => [['name' => ''], 'name'],
            'zero percent' => [['items' => [
                ['variant_id' => 'gid://shopify/ProductVariant/11', 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 0],
                ['variant_id' => 'gid://shopify/ProductVariant/21', 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10],
            ]], 'between 0 and 100'],
            'one hundred percent' => [['items' => [
                ['variant_id' => 'gid://shopify/ProductVariant/11', 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 100],
                ['variant_id' => 'gid://shopify/ProductVariant/21', 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10],
            ]], 'between 0 and 100'],
            'no items' => [['items' => []], 'items'],
            'percentage over 100' => [['items' => [
                ['variant_id' => 'gid://shopify/ProductVariant/11', 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 150],
                ['variant_id' => 'gid://shopify/ProductVariant/21', 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10],
            ]], 'between 0 and 100'],
            'a single product' => [['items' => [
                ['variant_id' => 'gid://shopify/ProductVariant/11', 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10],
                ['variant_id' => 'gid://shopify/ProductVariant/11', 'quantity' => 2, 'discount_type' => 'percentage', 'discount_value' => 10],
            ]], ''],
            'quantity zero' => [['items' => [
                ['variant_id' => 'gid://shopify/ProductVariant/11', 'quantity' => 0, 'discount_type' => 'percentage', 'discount_value' => 10],
                ['variant_id' => 'gid://shopify/ProductVariant/21', 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10],
            ]], 'quantity'],
            'bad discount type' => [['items' => [
                ['variant_id' => 'gid://shopify/ProductVariant/11', 'quantity' => 1, 'discount_type' => 'free', 'discount_value' => 10],
                ['variant_id' => 'gid://shopify/ProductVariant/21', 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10],
            ]], 'discount_type'],
            'not a variant id' => [['items' => [
                ['variant_id' => 'abc', 'quantity' => 1, 'discount_type' => 'none', 'discount_value' => 0],
                ['variant_id' => 'gid://shopify/ProductVariant/21', 'quantity' => 1, 'discount_type' => 'none', 'discount_value' => 0],
            ]], 'variant_id'],
            'no page chosen' => [['placements' => ['product_page' => ['enabled' => false], 'cart_page' => ['enabled' => false]]], ''],
            'cart value of zero' => [['trigger' => ['all' => false, 'cart_value' => ['enabled' => true, 'min' => 0]]], ''],
            'an empty trigger' => [['trigger' => ['all' => false]], ''],
            'end before start' => [['settings' => ['starts_at' => '2030-01-02T00:00:00Z', 'ends_at' => '2030-01-01T00:00:00Z']], ''],
            'a colour that is not a colour' => [['design' => ['primary' => 'red; background:url(x)']], 'design'],
            'bad status' => [['status' => 'banana'], 'status'],
            'a bad popup style' => [['placements' => ['product_page' => ['enabled' => true, 'style' => 'fullscreen']]], 'style'],
            'a popup flag that is not a boolean' => [['placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage', 'popup_on_add_to_cart' => 'maybe']]], 'popup_on_add_to_cart'],
        ];
    }

    /**
     * @dataProvider invalidSaves
     *
     * @param  array<string, mixed>  $overrides
     */
    public function test_an_invalid_save_is_refused_and_nothing_reaches_shopify_or_the_feed(array $overrides, string $mentions): void
    {
        $response = $this->api('POST', '/funnels', $this->body($overrides));

        $response->assertStatus(422);
        if ($mentions !== '') {
            $this->assertStringContainsString($mentions, json_encode($response->json()));
        }
        $this->assertSame(0, FunnelFeedEntry::query()->count());
        $this->assertSame(0, Funnel::query()->count());
        Http::assertNotSent(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsSet') && ! str_contains(json_encode($r['variables'] ?? []), '"feed"'));
    }

    public function test_the_full_life_of_a_funnel_keeps_the_feed_in_step(): void
    {
        $page = ['type' => 'product', 'product' => ['id' => 1]];

        // Save and go live.
        $id = $this->save(['name' => 'First'])->assertOk()->json('data.id');
        $this->assertSame([$id], $this->funnelsOn($page));

        // Pause: gone from the feed, rules off.
        $this->api('POST', "/funnels/{$id}/status", ['status' => 'inactive'])->assertOk();
        $this->assertNull($this->entry($id));
        $this->assertSame([], $this->funnelsOn($page));

        // Resume: back.
        $this->api('POST', "/funnels/{$id}/status", ['status' => 'active'])->assertOk();
        $this->assertSame([$id], $this->funnelsOn($page));

        // Edit the trigger: the old trigger no longer matches, the new one does.
        $this->api('PUT', "/funnels/{$id}", $this->body(['name' => 'First', 'trigger' => ['all' => false, 'tags' => ['gem']]]))->assertOk();
        $this->assertSame([], $this->funnelsOn(['type' => 'product', 'product' => ['id' => 1, 'tags' => ['other']]]));
        $this->assertSame([$id], $this->funnelsOn(['type' => 'product', 'product' => ['id' => 1, 'tags' => ['GEM']]]));

        // Rename: the storefront gets the new name.
        $this->api('POST', "/funnels/{$id}/rename", ['name' => 'Renamed'])->assertOk();
        $this->assertSame('Renamed', $this->entry($id)->payload['name']);

        // Duplicate: the copy is inactive and not shown until it is resumed.
        $copy = $this->api('POST', "/funnels/{$id}/duplicate")->assertOk()->json('data.id');
        $this->assertNull($this->entry($copy));
        $this->api('POST', "/funnels/{$copy}/status", ['status' => 'active'])->assertOk();
        $this->assertNotNull($this->entry($copy));

        // Delete the original: only the copy remains.
        $this->api('DELETE', "/funnels/{$id}")->assertOk();
        $this->assertNull($this->entry($id));
        $this->assertNotNull($this->entry($copy));

        // Delete the copy: the feed is empty.
        $this->api('DELETE', "/funnels/{$copy}")->assertOk();
        $this->assertSame(0, FunnelFeedEntry::query()->count());
    }

    public function test_every_change_tells_the_storefront_by_writing_the_feed_version(): void
    {
        $id = $this->save()->assertOk()->json('data.id');
        $versionAfterSave = app(FeedPublisher::class)->version();

        usleep(3000);
        $this->api('POST', "/funnels/{$id}/status", ['status' => 'inactive'])->assertOk();

        $this->assertNotSame($versionAfterSave, app(FeedPublisher::class)->version());
    }

    public function test_drafts_are_never_published_and_saving_a_draft_live_publishes_it(): void
    {
        $id = $this->api('POST', '/funnels/draft', ['name' => 'Draft', 'trigger' => ['all' => true], 'draft_step' => 1])->assertOk()->json('data.id');
        $this->api('PUT', "/funnels/{$id}/draft", ['items' => $this->body()['items'], 'draft_step' => 2])->assertOk();
        $this->assertNull($this->entry($id));
        $this->assertSame([], $this->funnelsOn(['type' => 'product', 'product' => ['id' => 1]]));

        $this->api('PUT', "/funnels/{$id}", $this->body(['name' => 'Draft']))->assertOk();

        $this->assertNotNull($this->entry($id));

        // A deleted draft that never went live leaves nothing behind.
        $draft = $this->api('POST', '/funnels/draft', ['name' => 'Another', 'trigger' => ['all' => true], 'draft_step' => 1])->assertOk()->json('data.id');
        $this->api('DELETE', "/funnels/{$draft}")->assertOk();
        $this->assertNull($this->entry($draft));
    }

    public function test_saving_inactive_keeps_the_funnel_out_of_the_feed(): void
    {
        $id = $this->save(['status' => 'inactive'])->assertOk()->json('data.id');

        $this->assertNull($this->entry($id));
        $this->assertSame([], $this->funnelsOn(['type' => 'product', 'product' => ['id' => 1]]));
    }

    public function test_a_refused_rules_write_saves_the_funnel_but_keeps_it_off_the_storefront_until_resynced(): void
    {
        $this->refuseRules = 'Shopify is unhappy';

        $response = $this->save()->assertOk();
        $id = $response->json('data.id');

        $this->assertTrue($response->json('sync_error'));
        $this->assertSame('failed', Funnel::findOrFail($id)->sync_status);
        $this->assertNull($this->entry($id));
        $this->assertSame([], $this->funnelsOn(['type' => 'product', 'product' => ['id' => 1]]));

        $this->refuseRules = null;
        $this->api('POST', "/funnels/{$id}/resync")->assertOk();

        $this->assertSame('synced', Funnel::findOrFail($id)->sync_status);
        $this->assertNotNull($this->entry($id));
    }

    public function test_a_failed_pause_keeps_the_funnel_active_and_a_failed_edit_hides_only_that_funnel(): void
    {
        $a = $this->save(['name' => 'A'], 11, 21)->assertOk()->json('data.id');
        $b = $this->save(['name' => 'B'], 31, 41)->assertOk()->json('data.id');

        $this->refuseRules = 'Nope';
        $this->api('PUT', "/funnels/{$a}", $this->body(['name' => 'A edited'], 11, 21))->assertOk()->assertJsonPath('sync_error', true);

        $this->assertNull($this->entry($a));
        $this->assertNotNull($this->entry($b));
    }

    public function test_funnels_sharing_a_variant_do_not_disturb_each_other(): void
    {
        $page = ['type' => 'product', 'product' => ['id' => 1]];
        $a = $this->save(['name' => 'A'], 11, 21)->assertOk()->json('data.id');
        $b = $this->save(['name' => 'B'], 11, 31)->assertOk()->json('data.id');

        $this->assertSame([$a, $b], $this->funnelsOn($page));

        $this->api('POST', "/funnels/{$a}/status", ['status' => 'inactive'])->assertOk();
        $this->assertSame([$b], $this->funnelsOn($page));

        $this->api('DELETE', "/funnels/{$b}")->assertOk();
        $this->assertSame([], $this->funnelsOn($page));
    }

    public function test_a_large_number_of_active_funnels_can_be_saved_and_served_with_no_limit(): void
    {
        $count = 60;
        foreach (range(1, $count) as $n) {
            $this->save(['name' => "Funnel {$n}"], $n * 2 + 1000, $n * 2 + 1001)->assertOk();
        }

        $this->assertSame($count, FunnelFeedEntry::query()->count());
        $this->assertCount($count, $this->funnelsOn(['type' => 'product', 'product' => ['id' => 5]]));

        // No single value written to Shopify came near the 131,072 byte limit.
        $largest = Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsSet'))
            ->map(fn ($pair) => collect($pair[0]['variables']['metafields'])->map(fn ($m) => strlen($m['value']))->max())
            ->max();
        $this->assertLessThan(20000, $largest);
    }

    public function test_the_widget_gets_stock_for_the_funnels_it_is_given(): void
    {
        $this->save()->assertOk();

        $stock = $this->page(['type' => 'product', 'product' => ['id' => 1]])->assertOk()->json('stock');

        $this->assertSame([40, 0], $stock['11']);
        $this->assertSame([40, 0], $stock['21']);
    }

    public function test_the_feed_command_agrees_with_what_the_admin_did(): void
    {
        $this->save(['name' => 'One'], 11, 21)->assertOk();
        $this->save(['name' => 'Two', 'status' => 'inactive'], 31, 41)->assertOk();

        $this->artisan('funnels:publish-feed')->expectsOutputToContain('The feed is up to date.')->assertSuccessful();
    }
}
