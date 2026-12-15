<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use App\Models\Funnels\SharedBundleDiscount;
use App\Services\Bundles\ShopifyApiException;
use App\Services\Funnels\FunnelSyncService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * The shared automatic discounts of the bundle Function, one per Combine Class (ADR 0032, ticket 05).
 */
class SharedBundleDiscountTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    /** Active automatic discounts the fake store reports. */
    protected int $activeCount = 0;

    /** Status of an existing shared discount in the fake store: ACTIVE, EXPIRED, or null when it was deleted. */
    protected ?string $nodeStatus = 'ACTIVE';

    /** A userError message the create mutation answers with. */
    protected ?string $createError = null;

    protected int $nextId = 100;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        config([
            'bundles.discount_mode' => 'shared',
            'bundles.funnel.variant_rules_max_bytes' => 4000,
            'bundles.funnel.rule_sync_connection' => 'sync',
            'bundles.funnel.rule_sync_lock_wait' => 1,
            'bundles.discount_function_handle' => 'bundle-discount',
        ]);

        $byId = collect([
            $this->variantNode(11, ['product' => 1, 'price' => '10.00']),
            $this->variantNode(21, ['product' => 2, 'price' => '20.00']),
        ])->keyBy('id');

        Http::fake(['*/admin/api/*/graphql.json' => function (Request $request) use ($byId) {
            $query = $request['query'] ?? '';

            return Http::response(['data' => match (true) {
                str_contains($query, 'nodes(ids') => ['nodes' => collect($request['variables']['ids'] ?? [])->map(fn ($id) => $byId->get($id))->all()],
                str_contains($query, 'discountNodesCount') => ['discountNodesCount' => ['count' => $this->activeCount]],
                str_contains($query, 'discountNode(') => ['discountNode' => $this->nodeStatus === null ? null : ['id' => 'x', 'discount' => ['status' => $this->nodeStatus]]],
                str_contains($query, 'discountAutomaticActivate') => ['discountAutomaticActivate' => ['automaticDiscountNode' => ['id' => 'x'], 'userErrors' => []]],
                str_contains($query, 'discountAutomaticAppCreate') => ['discountAutomaticAppCreate' => $this->createError
                    ? ['automaticAppDiscount' => null, 'userErrors' => [['field' => ['automaticAppDiscount'], 'message' => $this->createError]]]
                    : ['automaticAppDiscount' => ['discountId' => 'gid://shopify/DiscountAutomaticApp/'.$this->nextId++], 'userErrors' => []]],
                str_contains($query, 'currentAppInstallation') => ['currentAppInstallation' => ['id' => 'gid://shopify/AppInstallation/1']],
                str_contains($query, 'currencyCode') => ['shop' => ['currencyCode' => 'GBP']],
                str_contains($query, 'metafieldsSet') => ['metafieldsSet' => ['metafields' => [['id' => 'gid://shopify/Metafield/1']], 'userErrors' => []]],
                str_contains($query, 'metafieldsDelete') => ['metafieldsDelete' => ['deletedMetafields' => [], 'userErrors' => []]],
                default => ['shopifyFunctions' => ['nodes' => [['title' => 'Scott bundle discount', 'apiType' => 'discount']]]],
            }]);
        }]);
    }

    protected function api(string $method, string $uri, array $body = [])
    {
        return $this->json($method, "/api/shopify-app{$uri}", $body, $this->sessionHeaders());
    }

    protected function sync(Funnel $funnel, string $operation = 'update'): void
    {
        app(FunnelSyncService::class)->sync($funnel->fresh('items'), $operation);
    }

    protected function sent(string $needle): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', $needle))->count();
    }

    /**
     * The inputs of the discount creations, in order.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function created(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'discountAutomaticAppCreate'))
            ->map(fn ($pair) => $pair[0]['variables']['discount'])
            ->values()
            ->all();
    }

    protected function ruleWrites(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsSet') && ($r['variables']['metafields'][0]['key'] ?? '') === 'rules')->count();
    }

    /**
     * An active funnel of a Combine Class (bit 0 = order discounts, bit 1 = shipping discounts).
     *
     * @param  array<int, array<int, mixed>>  $rows  [variant, product, quantity, type, value]
     * @param  array<string, mixed>  $attributes
     */
    protected function funnel(int $class, array $rows = [[11, 1], [21, 2]], array $attributes = []): Funnel
    {
        $funnel = Funnel::create($attributes + [
            'shop_domain' => self::SHOP, 'name' => 'Funnel', 'status' => Funnel::ACTIVE,
            'trigger' => ['all' => true], 'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => [
                'variant_selection' => 'separate',
                'combine_with_order_discounts' => (bool) ($class & 1),
                'combine_with_shipping_discounts' => (bool) ($class & 2),
            ],
            'design' => [], 'translations' => [],
        ]);
        foreach ($rows as $position => $row) {
            [$variant, $product, $quantity, $type, $value] = $row + [2 => 1, 3 => 'percentage', 4 => 10];
            $funnel->items()->create([
                'product_id' => "gid://shopify/Product/{$product}", 'variant_id' => self::variantId($variant), 'product_title' => "Product {$product}",
                'variant_title' => 'Default Title', 'price' => 20, 'quantity' => $quantity, 'discount_type' => $type,
                'discount_value' => $value, 'position' => $position,
            ]);
        }

        return $funnel->load('items');
    }

    public function test_the_first_funnel_of_a_class_creates_its_discount_with_the_expected_input(): void
    {
        $this->sync($this->funnel(3), 'create');

        $this->assertCount(1, $this->created());
        $input = $this->created()[0];
        $this->assertSame('Scott bundle discounts: combines with order and shipping discounts', $input['title']);
        $this->assertSame('bundle-discount', $input['functionHandle']);
        $this->assertSame(['PRODUCT'], $input['discountClasses']);
        $this->assertNull($input['endsAt']);
        $this->assertNotEmpty($input['startsAt']);
        $this->assertSame(['productDiscounts' => true, 'orderDiscounts' => true, 'shippingDiscounts' => true], $input['combinesWith']);
        $this->assertSame([['namespace' => 'zymox_funnels', 'key' => 'class', 'type' => 'single_line_text_field', 'value' => '3']], $input['metafields']);

        $row = SharedBundleDiscount::sole();
        $this->assertSame([self::SHOP, 3, 'gid://shopify/DiscountAutomaticApp/100'], [$row->shop_domain, $row->combine_class, $row->discount_id]);
    }

    public function test_each_class_gets_its_own_title_combine_flags_and_class_metafield(): void
    {
        $expected = [
            0 => ['combines with product discounts only', false, false],
            1 => ['combines with order discounts', true, false],
            2 => ['combines with shipping discounts', false, true],
            3 => ['combines with order and shipping discounts', true, true],
        ];

        foreach ($expected as $class => [$text, $order, $shipping]) {
            $this->sync($this->funnel($class), 'create');
        }

        $created = $this->created();
        $this->assertCount(4, $created);
        $this->assertSame(4, SharedBundleDiscount::count());
        foreach ($expected as $class => [$text, $order, $shipping]) {
            $this->assertSame("Scott bundle discounts: {$text}", $created[$class]['title']);
            $this->assertSame(['productDiscounts' => true, 'orderDiscounts' => $order, 'shippingDiscounts' => $shipping], $created[$class]['combinesWith']);
            $this->assertSame((string) $class, $created[$class]['metafields'][0]['value']);
        }
        $this->assertCount(4, array_unique(array_column($created, 'title')));
    }

    public function test_a_second_funnel_of_the_same_class_reuses_the_discount(): void
    {
        $this->sync($this->funnel(3), 'create');
        $this->sync($this->funnel(3, [[31, 3], [41, 4]]), 'create');

        $this->assertCount(1, $this->created());
        $this->assertSame(1, SharedBundleDiscount::count());
        $this->assertSame(1, $this->sent('discountNode('));
        $this->assertSame(1, $this->sent('discountNodesCount'));
    }

    public function test_with_no_free_slot_the_sync_fails_before_any_rule_is_written(): void
    {
        $this->activeCount = 25;
        $funnel = $this->funnel(3);

        try {
            $this->sync($funnel, 'create');
            $this->fail('The sync should fail without a free slot.');
        } catch (ShopifyApiException $e) {
            $this->assertStringContainsString('Shopify allows 25 active automatic discounts per store and this store has 25', $e->getMessage());
            $this->assertStringContainsString('deactivate another automatic discount in Shopify', $e->getMessage());
        }

        $this->assertSame(0, $this->sent('discountAutomaticAppCreate'));
        $this->assertSame(0, $this->ruleWrites());
        $this->assertSame(0, SharedBundleDiscount::count());
        $this->assertSame('failed', $funnel->fresh()->sync_status);
        $this->assertSame([], (array) $funnel->fresh()->synced_variant_ids);
    }

    public function test_a_limit_error_from_shopify_gets_the_same_clear_message(): void
    {
        $this->createError = 'Limit of 25 automatic discounts reached. Deactivate an existing discount to add a new one.';

        try {
            $this->sync($this->funnel(3), 'create');
            $this->fail('The sync should fail on the limit error.');
        } catch (ShopifyApiException $e) {
            $this->assertStringContainsString('Shopify allows 25 active automatic discounts per store', $e->getMessage());
            $this->assertStringContainsString('The shared bundle discount needs one free slot', $e->getMessage());
        }

        $this->assertSame(0, $this->ruleWrites());
        $this->assertSame(0, SharedBundleDiscount::count());
    }

    public function test_a_failed_resume_reverts_the_status_when_there_is_no_slot(): void
    {
        $paused = $this->funnel(3, [[11, 1], [21, 2]], ['status' => Funnel::INACTIVE]);
        $this->activeCount = 25;

        $this->api('POST', "/funnels/{$paused->id}/status", ['status' => 'active'])
            ->assertStatus(502)
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'this store has 25'));

        $this->assertSame(Funnel::INACTIVE, $paused->fresh()->status);
        $this->assertSame(0, $this->ruleWrites());
    }

    public function test_a_discount_deleted_in_shopify_is_created_again(): void
    {
        $first = $this->funnel(3);
        $this->sync($first, 'create');
        $this->nodeStatus = null;

        $this->sync($this->funnel(3, [[31, 3], [41, 4]]), 'create');

        $this->assertCount(2, $this->created());
        $row = SharedBundleDiscount::sole();
        $this->assertSame('gid://shopify/DiscountAutomaticApp/101', $row->discount_id);
    }

    public function test_a_deactivated_discount_is_activated_again(): void
    {
        $this->sync($this->funnel(3), 'create');
        $this->nodeStatus = 'EXPIRED';

        $this->sync($this->funnel(3, [[31, 3], [41, 4]]), 'create');

        $this->assertCount(1, $this->created());
        $this->assertSame(1, $this->sent('discountAutomaticActivate'));
        $this->assertSame('gid://shopify/DiscountAutomaticApp/100', SharedBundleDiscount::sole()->discount_id);
    }

    public function test_a_funnel_that_changes_class_gets_the_new_discount_and_new_rules(): void
    {
        $funnel = $this->funnel(3);
        $this->sync($funnel, 'create');

        $funnel->update(['settings' => ['variant_selection' => 'separate', 'combine_with_order_discounts' => false, 'combine_with_shipping_discounts' => false]]);
        $this->sync($funnel, 'update');

        $this->assertSame([3, 0], SharedBundleDiscount::orderBy('id')->pluck('combine_class')->all());
        $this->assertSame('gid://shopify/DiscountAutomaticApp/100', SharedBundleDiscount::where('combine_class', 3)->value('discount_id'));
        $this->assertCount(2, $this->created());

        $lastRules = Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsSet') && ($r['variables']['metafields'][0]['key'] ?? '') === 'rules')->last()[0];
        $this->assertSame(0, json_decode($lastRules['variables']['metafields'][0]['value'], true)[0]['c']);
    }

    public function test_a_paused_funnel_a_deleted_funnel_and_a_funnel_without_a_discount_create_nothing(): void
    {
        $paused = $this->funnel(3, [[11, 1], [21, 2]], ['status' => Funnel::INACTIVE]);
        $this->sync($paused, 'create');

        $deleted = $this->funnel(3, [[31, 3], [41, 4]]);
        app(FunnelSyncService::class)->remove($deleted->fresh('items'));

        $plain = $this->funnel(3, [[51, 5, 1, 'none', 0], [61, 6, 1, 'none', 0]]);
        $this->sync($plain, 'create');

        $this->assertSame(0, $this->sent('discountAutomaticAppCreate'));
        $this->assertSame(0, $this->sent('discountNodesCount'));
        $this->assertSame(0, SharedBundleDiscount::count());
    }

    public function test_one_shop_has_one_discount_per_class(): void
    {
        SharedBundleDiscount::create(['shop_domain' => self::SHOP, 'combine_class' => 2, 'discount_id' => 'gid://shopify/DiscountAutomaticApp/1']);

        $this->expectException(QueryException::class);

        SharedBundleDiscount::create(['shop_domain' => self::SHOP, 'combine_class' => 2, 'discount_id' => 'gid://shopify/DiscountAutomaticApp/2']);
    }

    public function test_the_function_and_native_modes_never_touch_the_shared_discounts(): void
    {
        foreach (['function', 'native'] as $mode) {
            config(['bundles.discount_mode' => $mode]);
            // Native mode creates a basic discount, which the fake does not model; the sync may fail there.
            try {
                $this->sync($this->funnel(3), 'create');
            } catch (\Throwable) {
                // not what this test is about
            }
        }

        $this->assertSame(0, SharedBundleDiscount::count());
        $this->assertSame(0, $this->sent('discountNodesCount'));
    }

    public function test_the_setup_status_lists_the_shared_discounts_only_in_the_shared_mode(): void
    {
        $this->sync($this->funnel(3), 'create');
        $this->sync($this->funnel(0, [[31, 3], [41, 4]]), 'create');

        $this->api('GET', '/setup')->assertOk()->assertJsonPath('discount.mode', 'shared')->assertJsonPath('discount.shared_discounts', [
            ['combine_class' => 0, 'discount_id' => 'gid://shopify/DiscountAutomaticApp/101'],
            ['combine_class' => 3, 'discount_id' => 'gid://shopify/DiscountAutomaticApp/100'],
        ]);

        config(['bundles.discount_mode' => 'function']);
        $this->assertArrayNotHasKey('shared_discounts', $this->api('GET', '/setup')->assertOk()->json('discount'));
    }
}
