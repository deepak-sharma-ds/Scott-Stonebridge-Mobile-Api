<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\FunnelItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ShopifyApp\Concerns\EvaluatesBundleDiscount;
use Tests\TestCase;

/**
 * Every combination of the bundle discount, end to end from the rules the backend writes to the cents the cart is
 * charged, compared with what the admin and the widget show (FunnelItem). The Function is run through a literal PHP
 * port (EvaluatesBundleDiscount).
 */
class SharedBundleCalculationTest extends TestCase
{
    use EvaluatesBundleDiscount;
    use RefreshDatabase;

    /** @return array<int, array{0: string, 1: float}> */
    protected static function discounts(): array
    {
        return [[FunnelItem::PERCENTAGE, 15.0], [FunnelItem::FIXED, 5.0], [FunnelItem::NONE, 0.0]];
    }

    protected static function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }

    /**
     * Two products at exactly their bundle quantities: the cart is charged exactly what the admin and widget show,
     * for every type, quantity, mode, Combine Class and "allow single" combination, and only by the discount of the
     * funnel's own class.
     */
    public function test_a_complete_bundle_is_charged_what_the_admin_shows_for_every_combination(): void
    {
        $cases = 0;
        $prices = [1 => 19.99, 2 => 7.50];

        foreach (['separate', 'dropdown'] as $mode) {
            foreach (self::discounts() as [$type1, $value1]) {
                foreach (self::discounts() as [$type2, $value2]) {
                    foreach ([1, 2, 3] as $qty1) {
                        foreach ([1, 2, 3] as $qty2) {
                            foreach ([false, true] as $single) {
                                foreach ([0, 1, 2, 3] as $class) {
                                    if ($type1 === 'none' && $type2 === 'none') {
                                        continue;
                                    }
                                    $funnel = $this->memoryFunnel(7, [
                                        ['variant' => 11, 'product' => 1, 'qty' => $qty1, 'type' => $type1, 'value' => $value1, 'price' => $prices[1]],
                                        ['variant' => 21, 'product' => 2, 'qty' => $qty2, 'type' => $type2, 'value' => $value2, 'price' => $prices[2]],
                                    ], [
                                        'variant_selection' => $mode, 'allow_single' => $single,
                                        'combine_with_order_discounts' => (bool) ($class & 1),
                                        'combine_with_shipping_discounts' => (bool) ($class & 2),
                                    ]);
                                    $rules = $this->rulesOf([$funnel]);
                                    $lines = [$this->line('a', 11, $qty1, 1999, 7), $this->line('b', 21, $qty2, 750, 7)];

                                    $own = $this->runFunction($lines, $rules, $class);
                                    $label = "{$mode} {$type1}/{$type2} q{$qty1}/{$qty2} single=".(int) $single." class={$class}";

                                    $shown = [
                                        'a' => self::cents(FunnelItem::discountedLine($prices[1], $type1, $value1, $qty1)),
                                        'b' => self::cents(FunnelItem::discountedLine($prices[2], $type2, $value2, $qty2)),
                                    ];
                                    $gross = ['a' => 1999 * $qty1, 'b' => 750 * $qty2];
                                    foreach (['a', 'b'] as $key) {
                                        $this->assertSame($shown[$key], $gross[$key] - ($own[$key] ?? 0), "{$label} line {$key}");
                                    }

                                    foreach (array_diff([0, 1, 2, 3], [$class]) as $other) {
                                        $this->assertSame([], $this->runFunction($lines, $rules, $other), "{$label}: class {$other} must not touch it");
                                    }
                                    $cases++;
                                }
                            }
                        }
                    }
                }
            }
        }

        $this->assertSame(2 * 8 * 9 * 2 * 4, $cases);
    }

    /**
     * The cart's cent rounding (per-unit price rounded to cents) equals the backend's, so the totals in the admin,
     * the funnel preview, the MAP check and the cart agree to the cent.
     */
    public function test_the_percentage_rounding_of_the_cart_equals_the_backends(): void
    {
        $cases = 0;
        $prices = [0.99, 1.01, 1.5, 4.62, 5.86, 7.1, 9.48, 10.01, 12.34, 16.99, 19.99, 24.95, 33.33, 80, 123.45, 999.99];
        $percentages = [1, 5, 7.5, 10, 12.5, 15, 17.5, 20, 25, 33, 33.33, 40, 45, 50, 62.5, 75, 99];

        foreach ($prices as $price) {
            foreach ($percentages as $percentage) {
                foreach ([1, 2, 3, 5] as $qty) {
                    $funnel = $this->memoryFunnel(7, [
                        ['variant' => 11, 'product' => 1, 'qty' => $qty, 'type' => 'percentage', 'value' => $percentage, 'price' => $price],
                        ['variant' => 21, 'product' => 2, 'qty' => 1, 'type' => 'none', 'value' => 0, 'price' => 5],
                    ], ['allow_single' => true]);
                    $lines = [$this->line('a', 11, $qty, self::cents($price), 7)];
                    $off = $this->runFunction($lines, $this->rulesOf([$funnel]), 3)['a'] ?? 0;

                    $this->assertSame(
                        self::cents(FunnelItem::discountedLine($price, 'percentage', $percentage, $qty)),
                        self::cents($price) * $qty - $off,
                        "{$percentage}% off {$price} x{$qty}",
                    );
                    $cases++;
                }
            }
        }

        $this->assertSame(16 * 17 * 4, $cases);
    }

    /**
     * Above the bundle quantity the saving per unit does not change, for a percentage and for a fixed amount, so a
     * customer who raises a quantity never sees the discount jump.
     */
    public function test_the_saving_per_unit_is_the_same_at_every_quantity_above_the_bundle_quantity(): void
    {
        foreach ([['percentage', 20.0], ['fixed', 6.0]] as [$type, $value]) {
            foreach ([1, 2, 3] as $qty) {
                $funnel = $this->memoryFunnel(7, [
                    ['variant' => 11, 'product' => 1, 'qty' => $qty, 'type' => $type, 'value' => $value, 'price' => 20],
                    ['variant' => 21, 'product' => 2, 'qty' => 1, 'type' => 'none', 'value' => 0],
                ]);
                $rules = $this->rulesOf([$funnel]);

                $perUnit = [];
                for ($have = $qty; $have <= 9; $have++) {
                    $off = $this->runFunction([$this->line('a', 11, $have, 2000, 7), $this->line('b', 21, 1, 500, 7)], $rules, 3)['a'] ?? 0;
                    $perUnit[] = $off / $have;
                }
                foreach ($perUnit as $each) {
                    $this->assertEqualsWithDelta($perUnit[0], $each, 0.5, "{$type} q{$qty}");
                }
            }
        }
    }

    /**
     * Incomplete bundles: with "allow single" off nothing is discounted until every product is complete; with it on
     * each product is judged alone. Checked for every combination of how many of each product the cart holds.
     */
    public function test_incomplete_bundles_follow_the_allow_single_rule(): void
    {
        $cases = 0;
        foreach ([false, true] as $single) {
            foreach ([0, 1, 2, 3] as $have1) {
                foreach ([0, 1, 2, 3] as $have2) {
                    foreach ([0, 1, 2, 3] as $have3) {
                        $qty = [11 => 2, 21 => 1, 31 => 3];
                        $funnel = $this->memoryFunnel(7, [
                            ['variant' => 11, 'product' => 1, 'qty' => 2, 'type' => 'percentage', 'value' => 10, 'price' => 20],
                            ['variant' => 21, 'product' => 2, 'qty' => 1, 'type' => 'fixed', 'value' => 4, 'price' => 20],
                            ['variant' => 31, 'product' => 3, 'qty' => 3, 'type' => 'percentage', 'value' => 50, 'price' => 20],
                        ], ['allow_single' => $single]);
                        $have = [11 => $have1, 21 => $have2, 31 => $have3];
                        $lines = [];
                        foreach ($have as $variant => $count) {
                            if ($count > 0) {
                                $lines[] = $this->line("v{$variant}", $variant, $count, 2000, 7);
                            }
                        }

                        $off = $this->runFunction($lines, $this->rulesOf([$funnel]), 3);
                        $complete = $have1 >= 2 && $have2 >= 1 && $have3 >= 3;
                        foreach ($have as $variant => $count) {
                            $discounted = $count > 0 && ($single ? $count >= $qty[$variant] : $complete);
                            $this->assertSame($discounted, isset($off["v{$variant}"]), 'single='.(int) $single." have={$have1}/{$have2}/{$have3} variant {$variant}");
                        }
                        $cases++;
                    }
                }
            }
        }

        $this->assertSame(128, $cases);
    }

    /**
     * Variant dropdown: only one variant per product is discounted (the first in the cart that has its own bundle
     * quantity), with that variant's own type and value; the other variant of the same product gets nothing.
     */
    public function test_a_dropdown_product_discounts_only_the_chosen_variant_with_its_own_terms(): void
    {
        $rows = [
            ['variant' => 11, 'product' => 1, 'qty' => 1, 'type' => 'percentage', 'value' => 40, 'price' => 20, 'default' => true],
            ['variant' => 12, 'product' => 1, 'qty' => 2, 'type' => 'fixed', 'value' => 4, 'price' => 30],
            ['variant' => 21, 'product' => 2, 'qty' => 1, 'type' => 'fixed', 'value' => 1, 'price' => 10, 'default' => true],
            ['variant' => 22, 'product' => 2, 'qty' => 3, 'type' => 'percentage', 'value' => 10, 'price' => 10],
        ];
        foreach ([false, true] as $single) {
            $funnel = $this->memoryFunnel(7, $rows, ['variant_selection' => 'dropdown', 'allow_single' => $single]);
            $rules = $this->rulesOf([$funnel]);
            $this->assertSame([[11, 12], [21, 22]], $rules[11][0]['o']);

            // Variant 12 (qty 2, fixed 4 -> 2 per unit) chosen for product 1; variant 22 (qty 3, 10%) for product 2.
            $lines = [$this->line('p1', 12, 2, 3000, 7), $this->line('p2', 22, 3, 1000, 7)];
            $this->assertSame(['p1' => 400, 'p2' => 300], $this->runFunction($lines, $rules, 3), 'single='.(int) $single);

            // The customer holds both variants of product 1: the first in the cart wins, the second gets nothing.
            $both = [$this->line('x12', 12, 2, 3000, 7), $this->line('x11', 11, 1, 2000, 7), $this->line('p2', 22, 3, 1000, 7)];
            $off = $this->runFunction($both, $rules, 3);
            $this->assertSame(400, $off['x12']);
            $this->assertArrayNotHasKey('x11', $off);

            // Variant 12 below its own quantity does not count, so variant 11 (qty 1) is the chosen one.
            $short = [$this->line('x12', 12, 1, 3000, 7), $this->line('x11', 11, 1, 2000, 7), $this->line('p2', 22, 3, 1000, 7)];
            $off = $this->runFunction($short, $rules, 3);
            $this->assertArrayNotHasKey('x12', $off);
            $this->assertSame(800, $off['x11']);
        }
    }

    /**
     * Product-1 is in two funnels with different discounts: each cart line is discounted by the funnel it is tagged
     * with only, never by the other, never twice.
     */
    public function test_funnels_sharing_a_variant_never_leak_into_each_other(): void
    {
        $a = $this->memoryFunnel(5, [
            ['variant' => 11, 'product' => 1, 'qty' => 1, 'type' => 'percentage', 'value' => 10, 'price' => 20],
            ['variant' => 21, 'product' => 2, 'qty' => 1, 'type' => 'percentage', 'value' => 10, 'price' => 10],
        ]);
        $b = $this->memoryFunnel(9, [
            ['variant' => 11, 'product' => 1, 'qty' => 2, 'type' => 'fixed', 'value' => 6, 'price' => 20],
            ['variant' => 31, 'product' => 3, 'qty' => 1, 'type' => 'percentage', 'value' => 50, 'price' => 8],
        ]);
        $rules = $this->rulesOf([$a, $b]);
        $this->assertSame([5, 9], array_column($rules[11], 'f'));

        // Tagged with A: 10% of 20 = 2.00; and A's second product 1.00.
        $this->assertSame(['x' => 200, 'y' => 100], $this->runAllClasses([$this->line('x', 11, 1, 2000, 5), $this->line('y', 21, 1, 1000, 5)], $rules));

        // Tagged with B: the fixed 6 for two units = 3 per unit -> 6.00 for the line; product 3 is 50% = 4.00.
        $this->assertSame(['x' => 600, 'z' => 400], $this->runAllClasses([$this->line('x', 11, 2, 2000, 9), $this->line('z', 31, 1, 800, 9)], $rules));

        // Both bundles in one cart on separate lines (different tags never merge): each by its own funnel.
        $cart = [
            $this->line('xa', 11, 1, 2000, 5), $this->line('ya', 21, 1, 1000, 5),
            $this->line('xb', 11, 2, 2000, 9), $this->line('zb', 31, 1, 800, 9),
        ];
        $this->assertSame(['xa' => 200, 'ya' => 100, 'xb' => 600, 'zb' => 400], $this->runAllClasses($cart, $rules));

        // Untagged, wrongly tagged and unknown-funnel lines get nothing.
        $this->assertSame([], $this->runAllClasses([$this->line('u', 11, 3, 2000, null), $this->line('w', 21, 3, 1000, 9), $this->line('k', 11, 1, 2000, 123)], $rules));

        // B's bundle is incomplete (no product 3) while A's is complete: only A is discounted.
        $partial = [$this->line('xa', 11, 1, 2000, 5), $this->line('ya', 21, 1, 1000, 5), $this->line('xb', 11, 2, 2000, 9)];
        $this->assertSame(['xa' => 200, 'ya' => 100], $this->runAllClasses($partial, $rules));
    }

    /**
     * Four funnels with the same products and a different Combine Class each: every funnel is discounted by exactly
     * one of the four shared discounts, so nothing is lost and nothing is counted twice.
     */
    public function test_every_funnel_is_discounted_by_exactly_one_combine_class_discount(): void
    {
        $funnels = [];
        foreach ([0, 1, 2, 3] as $class) {
            $funnels[] = $this->memoryFunnel(10 + $class, [
                ['variant' => 11, 'product' => 1, 'qty' => 1, 'type' => 'percentage', 'value' => 10 + $class, 'price' => 20],
                ['variant' => 21, 'product' => 2, 'qty' => 1, 'type' => 'fixed', 'value' => 1 + $class, 'price' => 10],
            ], ['combine_with_order_discounts' => (bool) ($class & 1), 'combine_with_shipping_discounts' => (bool) ($class & 2)]);
        }
        $rules = $this->rulesOf($funnels);

        $cart = [];
        $expected = [];
        foreach ([0, 1, 2, 3] as $class) {
            $cart[] = $this->line("a{$class}", 11, 1, 2000, 10 + $class);
            $cart[] = $this->line("b{$class}", 21, 1, 1000, 10 + $class);
            $expected["a{$class}"] = (int) round(2000 * (10 + $class) / 100);
            $expected["b{$class}"] = 100 * (1 + $class);
        }

        $this->assertSame($expected, $this->runAllClasses($cart, $rules));
        foreach ([0, 1, 2, 3] as $class) {
            $own = $this->runFunction($cart, $rules, $class);
            $this->assertSame(["a{$class}", "b{$class}"], array_keys($own), "class {$class} takes only its own funnel's lines");
        }
    }

    /**
     * Fixed amounts are in the shop currency and follow the cart's exchange rate; a percentage does not. A fixed
     * discount never takes more than the unit's price.
     */
    public function test_currency_rate_and_the_price_cap(): void
    {
        $funnel = $this->memoryFunnel(7, [
            ['variant' => 11, 'product' => 1, 'qty' => 2, 'type' => 'fixed', 'value' => 10, 'price' => 20],
            ['variant' => 21, 'product' => 2, 'qty' => 1, 'type' => 'percentage', 'value' => 25, 'price' => 8],
        ]);
        $rules = $this->rulesOf([$funnel]);
        $cart = [$this->line('a', 11, 2, 2540, 7), $this->line('b', 21, 1, 1016, 7)];

        // Rate 1.27: 10 shop currency for the pair = 12.70, a percentage is 25% of the presentment price.
        $this->assertSame(['a' => 1270, 'b' => 254], $this->runFunction($cart, $rules, 3, 1.27));
        $this->assertSame(['a' => 800, 'b' => 200], $this->runFunction([$this->line('a', 11, 2, 2000, 7), $this->line('b', 21, 1, 800, 7)], $rules, 3, 0.8));

        // A fixed amount larger than the unit's presentment price is capped at the price (never a negative line).
        $cheap = [$this->line('a', 11, 2, 300, 7), $this->line('b', 21, 1, 800, 7)];
        $this->assertSame(600, $this->runFunction($cheap, $rules, 3)['a']);
    }

    /**
     * A funnel outside its schedule has no rules, so it discounts nothing; inside it does.
     */
    public function test_a_funnel_outside_its_schedule_gives_no_discount(): void
    {
        $rows = [
            ['variant' => 11, 'product' => 1, 'qty' => 1, 'type' => 'percentage', 'value' => 10, 'price' => 20],
            ['variant' => 21, 'product' => 2, 'qty' => 1, 'type' => 'percentage', 'value' => 10, 'price' => 20],
        ];
        $lines = [$this->line('a', 11, 1, 2000, 7), $this->line('b', 21, 1, 2000, 7)];
        $this->travelTo(now()->setDate(2027, 6, 15)->setTime(12, 0));

        $cases = [
            'not started' => [['starts_at' => '2027-06-16T00:00:00+00:00'], false],
            'running' => [['starts_at' => '2027-06-14T00:00:00+00:00', 'ends_at' => '2027-06-16T00:00:00+00:00'], true],
            'ended' => [['ends_at' => '2027-06-14T00:00:00+00:00'], false],
            'no dates' => [[], true],
        ];
        foreach ($cases as $name => [$settings, $discounted]) {
            $rules = $this->rulesOf([$this->memoryFunnel(7, $rows, $settings)]);
            $this->assertSame($discounted ? ['a' => 200, 'b' => 200] : [], $this->runAllClasses($lines, $rules), $name);
        }
    }
}
