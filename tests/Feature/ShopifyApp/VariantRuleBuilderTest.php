<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use App\Services\Funnels\FunnelService;
use App\Services\Funnels\VariantRuleBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Variant Rules of the shared bundle discount (ADR 0032, ticket 03): what each offer variant carries.
 */
class VariantRuleBuilderTest extends TestCase
{
    use RefreshDatabase;

    protected VariantRuleBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->builder = app(VariantRuleBuilder::class);
    }

    protected static function gid(int $n): string
    {
        return "gid://shopify/ProductVariant/{$n}";
    }

    /**
     * An active funnel. Each variant row: [variant, product, quantity, type, value, max, default].
     *
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<string, mixed>  $attributes
     */
    protected function funnel(array $rows, array $attributes = []): Funnel
    {
        $funnel = Funnel::create($attributes + [
            'shop_domain' => 'client-store.myshopify.com', 'name' => 'Funnel', 'status' => Funnel::ACTIVE,
            'trigger' => ['all' => true], 'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['variant_selection' => 'separate'], 'design' => [], 'translations' => [],
        ]);

        foreach ($rows as $position => $row) {
            [$variant, $product, $quantity, $type, $value] = $row + [2 => 1, 3 => 'percentage', 4 => 10];
            $funnel->items()->create([
                'product_id' => "gid://shopify/Product/{$product}", 'variant_id' => self::gid($variant), 'product_title' => "Product {$product}",
                'variant_title' => 'Default Title', 'price' => 20, 'quantity' => $quantity, 'max_quantity' => $row[5] ?? null,
                'discount_type' => $type, 'discount_value' => $value, 'position' => $position, 'is_default' => $row[6] ?? false,
            ]);
        }

        return $funnel->load('items');
    }

    public function test_a_variant_in_one_funnel_has_one_entry_in_the_draft_shape(): void
    {
        $funnel = $this->funnel([[11, 1, 2, 'percentage', 20, 5], [21, 2, 1, 'percentage', 20]]);

        $this->assertSame([[
            'f' => $funnel->id,
            'c' => 3,
            'm' => 'separate',
            'a' => false,
            'o' => [[11], [21]],
            'q' => 2,
            'x' => 5,
            't' => 'p',
            'v' => 20,
            'l' => 'BUNDLE OFFER 20% OFF',
        ]], $this->builder->forVariant(self::gid(11)));
    }

    public function test_a_variant_in_several_funnels_lists_them_by_funnel_id(): void
    {
        $first = $this->funnel([[11, 1], [21, 2]]);
        $second = $this->funnel([[11, 1], [31, 3]]);
        $third = $this->funnel([[41, 4], [51, 5]]);

        $this->assertSame([$first->id, $second->id], array_column($this->builder->forVariant(self::gid(11)), 'f'));
        $this->assertSame([], $this->builder->forVariant(self::gid(99)));
        $this->assertSame([$third->id], array_column($this->builder->forVariant(self::gid(41)), 'f'));
    }

    public function test_paused_draft_and_deleted_funnels_have_no_rules(): void
    {
        $this->funnel([[11, 1], [21, 2]], ['status' => Funnel::INACTIVE]);
        $this->funnel([[11, 1], [21, 2]], ['status' => Funnel::INACTIVE, 'published_at' => null, 'draft_step' => 2]);
        $this->funnel([[11, 1], [21, 2]])->delete();
        $live = $this->funnel([[11, 1], [21, 2]]);

        $this->assertSame([$live->id], array_column($this->builder->forVariant(self::gid(11)), 'f'));
    }

    public function test_a_funnel_can_be_left_out_and_a_candidate_added(): void
    {
        $stored = $this->funnel([[11, 1], [21, 2]]);
        $other = $this->funnel([[11, 1], [31, 3]]);

        $candidate = $this->builder->context(null, ['variant_selection' => 'separate'], [], [
            ['variant_id' => self::gid(11), 'product_id' => 'gid://shopify/Product/1', 'quantity' => 1, 'max_quantity' => null, 'discount_type' => 'percentage', 'discount_value' => 10, 'is_default' => false],
            ['variant_id' => self::gid(61), 'product_id' => 'gid://shopify/Product/6', 'quantity' => 1, 'max_quantity' => null, 'discount_type' => 'percentage', 'discount_value' => 10, 'is_default' => false],
        ]);

        $entries = $this->builder->forVariant(self::gid(11), $stored->id, $candidate);

        $this->assertSame([$other->id, 99999999], array_column($entries, 'f'));
        $this->assertSame([[11], [61]], $entries[1]['o']);
    }

    public function test_the_combine_class_comes_from_the_funnel_and_no_dates_are_in_the_rule(): void
    {
        $order = $this->funnel([[11, 1], [21, 2]], ['settings' => ['combine_with_order_discounts' => true, 'combine_with_shipping_discounts' => false]]);
        $shipping = $this->funnel([[11, 1], [21, 2]], ['settings' => ['combine_with_order_discounts' => false, 'combine_with_shipping_discounts' => true]]);
        $neither = $this->funnel([[11, 1], [21, 2]], ['settings' => [
            'combine_with_order_discounts' => false, 'combine_with_shipping_discounts' => false,
            'starts_at' => '2000-12-01T10:30:00+01:00', 'ends_at' => '2999-12-31T23:59:59Z',
        ]]);

        $entries = collect($this->builder->forVariant(self::gid(11)))->keyBy('f');

        $this->assertSame(1, $entries[$order->id]['c']);
        $this->assertSame(2, $entries[$shipping->id]['c']);
        $this->assertSame(0, $entries[$neither->id]['c']);
        foreach ($entries as $entry) {
            $this->assertArrayNotHasKey('s', $entry);
            $this->assertArrayNotHasKey('e', $entry);
        }
    }

    public function test_a_funnel_outside_its_window_has_no_rules_but_still_counts_in_the_worst_case(): void
    {
        $live = $this->funnel([[11, 1], [21, 2]]);
        $future = $this->funnel([[11, 1], [31, 3]], ['settings' => ['starts_at' => now()->addDay()->toIso8601String()]]);
        $past = $this->funnel([[11, 1], [41, 4]], ['settings' => ['ends_at' => now()->subDay()->toIso8601String()]]);
        $open = $this->funnel([[11, 1], [51, 5]], ['settings' => ['starts_at' => now()->subDay()->toIso8601String(), 'ends_at' => now()->addDay()->toIso8601String()]]);

        $this->assertSame([$live->id, $open->id], array_column($this->builder->forVariant(self::gid(11)), 'f'));
        $this->assertSame([], $this->builder->forVariant(self::gid(31)));
        $this->assertSame([$live->id, $future->id, $past->id, $open->id], array_column($this->builder->forFunnels(Funnel::with('items')->get(), null, true)[self::gid(11)], 'f'));
    }

    public function test_variant_level_values_are_used_and_dropdown_groups_the_bundle_by_product(): void
    {
        $funnel = $this->funnel(
            [[11, 1, 1, 'percentage', 10], [12, 1, 3, 'fixed', 9, 6, true], [21, 2, 1, 'none', 0]],
            ['settings' => ['variant_selection' => 'dropdown', 'allow_single' => true]],
        );

        $small = $this->builder->forVariant(self::gid(11))[0];
        $medium = $this->builder->forVariant(self::gid(12))[0];
        $other = $this->builder->forVariant(self::gid(21))[0];

        $this->assertSame([[11, 12], [21]], $medium['o']);
        $this->assertSame('dropdown', $medium['m']);
        $this->assertTrue($medium['a']);
        $this->assertSame([1, 'p', 10], [$small['q'], $small['t'], $small['v']]);
        $this->assertSame([3, 'f', 9, 6], [$medium['q'], $medium['t'], $medium['v'], $medium['x']]);
        $this->assertArrayNotHasKey('x', $small);
        $this->assertSame($funnel->id, $medium['f']);
        // A product without a discount stays in the bundle so it can complete, but has no value or label.
        $this->assertSame('n', $other['t']);
        $this->assertArrayNotHasKey('v', $other);
        $this->assertArrayNotHasKey('l', $other);
    }

    public function test_the_label_follows_the_funnels_text_and_a_fixed_amount_is_formatted(): void
    {
        $this->funnel([[11, 1, 2, 'fixed', 5.5], [21, 2]], ['translations' => ['discount_title' => 'Bundle saves {{DISCOUNT}}']]);

        $entry = $this->builder->forVariant(self::gid(11))[0];

        $this->assertSame(5.5, $entry['v']);
        $this->assertSame('Bundle saves GBP 5.50', $entry['l']);
    }

    public function test_a_funnel_where_no_line_has_a_discount_has_no_rules(): void
    {
        $this->funnel([[11, 1, 1, 'none', 0], [21, 2, 1, 'none', 0]]);

        $this->assertSame([], $this->builder->forVariant(self::gid(11)));
    }

    public function test_the_rules_of_many_funnels_are_built_in_one_pass(): void
    {
        $a = $this->funnel([[11, 1], [21, 2]]);
        $b = $this->funnel([[11, 1], [31, 3]]);

        $rules = $this->builder->forFunnels(Funnel::with('items')->get());

        $this->assertEqualsCanonicalizing([self::gid(11), self::gid(21), self::gid(31)], array_keys($rules));
        $this->assertSame([$a->id, $b->id], array_column($rules[self::gid(11)], 'f'));
        $this->assertSame([$a->id], array_column($rules[self::gid(21)], 'f'));
    }

    public function test_the_encoded_list_is_compact_json(): void
    {
        $this->funnel([[11, 1], [21, 2]]);

        $json = $this->builder->encode($this->builder->forVariant(self::gid(11)));

        $this->assertStringStartsWith('[{"f":', $json);
        $this->assertStringNotContainsString(' ', str_replace('BUNDLE OFFER 10% OFF', '', $json));
        $this->assertSame(json_decode($json, true), $this->builder->forVariant(self::gid(11)));
    }

    public function test_the_budget_is_the_config_but_never_above_what_shopify_passes_on(): void
    {
        $this->assertSame(4000, VariantRuleBuilder::maxBytes());

        config(['bundles.funnel.variant_rules_max_bytes' => 6000]);
        $this->assertSame(6000, VariantRuleBuilder::maxBytes());

        config(['bundles.funnel.variant_rules_max_bytes' => 50000]);
        $this->assertSame(10000, VariantRuleBuilder::maxBytes());

        config(['bundles.funnel.variant_rules_max_bytes' => 0]);
        $this->assertSame(4000, VariantRuleBuilder::maxBytes());
    }

    public function test_the_shipped_default_is_four_thousand_bytes(): void
    {
        $this->assertStringContainsString('BUNDLE_FUNNEL_VARIANT_RULES_MAX_BYTES=4000', file_get_contents(base_path('.env.example')));
        $this->assertStringContainsString("env('BUNDLE_FUNNEL_VARIANT_RULES_MAX_BYTES', 4000)", file_get_contents(config_path('bundles.php')));
    }

    public function test_the_numeric_id_is_the_number_after_the_gid_prefix(): void
    {
        $this->assertSame(48000000000001, VariantRuleBuilder::numericId('gid://shopify/ProductVariant/48000000000001'));
    }

    public function test_duplicating_a_funnel_does_not_copy_its_synced_variants(): void
    {
        $funnel = $this->funnel([[11, 1], [21, 2]]);
        $funnel->forceFill(['synced_variant_ids' => [self::gid(11)]])->save();

        $copy = app(FunnelService::class)->duplicate($funnel->fresh('items'));

        $this->assertSame([self::gid(11)], $funnel->fresh()->synced_variant_ids);
        $this->assertSame([], $copy->fresh()->synced_variant_ids);
    }
}
