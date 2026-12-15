<?php

namespace Tests\Feature\ShopifyApp\Concerns;

use App\Models\Funnels\Funnel;
use App\Models\Funnels\FunnelItem;
use App\Services\Funnels\VariantRuleBuilder;

/**
 * A line-by-line PHP port of the shared bundle Discount Function (shopify-bundle-app/extensions/bundle-discount/src/
 * cart_lines_discounts_generate_run.js), so the rules the backend writes can be run against carts and the savings
 * compared with what the admin and the widget show. The port is deliberately literal (same rounding, same choice of
 * the variant per offer product); when the Function changes, change this too.
 *
 * Money is handled in cents. A cart line is ['id' => string, 'variant' => int, 'qty' => int, 'unit' => int cents, 'tag' => ?int].
 */
trait EvaluatesBundleDiscount
{
    /**
     * A funnel in memory (not saved): its rules are built from these rows without a database.
     *
     * @param  array<int, array<string, mixed>>  $rows  variant, product, qty, type, value, price, default?, max?
     * @param  array<string, mixed>  $settings
     */
    protected function memoryFunnel(int $id, array $rows, array $settings = []): Funnel
    {
        $funnel = new Funnel([
            'name' => "Funnel {$id}", 'status' => Funnel::ACTIVE,
            'settings' => $settings + ['variant_selection' => 'separate'],
            'translations' => [],
        ]);
        $funnel->id = $id;
        $funnel->setRelation('items', collect($rows)->values()->map(fn (array $row, int $position) => new FunnelItem([
            'product_id' => 'gid://shopify/Product/'.$row['product'],
            'variant_id' => 'gid://shopify/ProductVariant/'.$row['variant'],
            'product_title' => 'Product '.$row['product'],
            'variant_title' => 'Default Title',
            'price' => $row['price'] ?? 20,
            'quantity' => $row['qty'] ?? 1,
            'max_quantity' => $row['max'] ?? null,
            'discount_type' => $row['type'] ?? FunnelItem::PERCENTAGE,
            'discount_value' => $row['value'] ?? 10,
            'position' => $position,
            'is_default' => $row['default'] ?? false,
        ])));

        return $funnel;
    }

    /**
     * The rule list of every variant of the given funnels, keyed by numeric variant id: what the backend would write.
     *
     * @param  array<int, Funnel>  $funnels
     * @return array<int, array<int, array<string, mixed>>>
     */
    protected function rulesOf(array $funnels): array
    {
        $rules = [];
        foreach (app(VariantRuleBuilder::class)->forFunnels($funnels) as $gid => $entries) {
            $rules[VariantRuleBuilder::numericId($gid)] = $entries;
        }

        return $rules;
    }

    /**
     * What the Discount Function of one Combine Class takes off each cart line, in cents, keyed by line id (lines
     * with no discount are left out).
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, array<int, array<string, mixed>>>  $rules  from rulesOf()
     * @return array<string, int>
     */
    protected function runFunction(array $lines, array $rules, int $class, float $rate = 1.0): array
    {
        $byFunnel = [];
        foreach ($lines as $line) {
            if ($line['tag'] === null) {
                continue;
            }
            $entry = null;
            foreach ($rules[$line['variant']] ?? [] as $candidate) {
                if ((string) $candidate['f'] === (string) $line['tag']) {
                    $entry = $candidate;
                    break;
                }
            }
            if ($entry === null || (string) $entry['c'] !== (string) $class) {
                continue;
            }
            $byFunnel[$line['tag']][] = ['line' => $line, 'entry' => $entry];
        }

        $discounts = [];
        foreach ($byFunnel as $rows) {
            foreach ($this->funnelCandidates($rows, $rate) as [$lineId, $cents]) {
                $discounts[$lineId] = ($discounts[$lineId] ?? 0) + $cents;
            }
        }

        return $discounts;
    }

    /**
     * @param  array<int, array{line: array<string, mixed>, entry: array<string, mixed>}>  $rows
     * @return array<int, array{0: string, 1: int}>
     */
    protected function funnelCandidates(array $rows, float $rate): array
    {
        $lines = array_column($rows, 'line');
        $first = $rows[0]['entry'];
        $single = (bool) ($first['a'] ?? false);

        $entryOf = [];
        foreach ($rows as $row) {
            $entryOf[$row['line']['variant']] = $row['entry'];
        }
        $have = fn (int $id) => array_sum(array_map(fn ($l) => $l['variant'] === $id ? $l['qty'] : 0, $lines));
        $order = function (int $id) use ($lines): int {
            foreach ($lines as $index => $line) {
                if ($line['variant'] === $id) {
                    return $index;
                }
            }

            return -1;
        };

        $lists = array_map(fn ($list) => array_map('intval', (array) $list), (array) ($first['o'] ?? []));
        $products = ($first['m'] ?? null) === 'separate' ? array_map(fn ($id) => [$id], array_merge(...$lists ?: [[]])) : $lists;
        if (! $products) {
            return [];
        }

        $chosen = array_map(function (array $list) use ($entryOf, $have, $order) {
            $ready = array_values(array_filter($list, fn ($id) => isset($entryOf[$id]) && $have($id) >= max(1, (int) ($entryOf[$id]['q'] ?? 1))));
            usort($ready, fn ($a, $b) => $order($a) <=> $order($b));

            return $ready[0] ?? null;
        }, $products);

        if (! $single && in_array(null, $chosen, true)) {
            return [];
        }

        $candidates = [];
        foreach ($chosen as $id) {
            if ($id === null) {
                continue;
            }
            $entry = $entryOf[$id];
            $type = ['p' => 'percentage', 'f' => 'fixed'][$entry['t'] ?? ''] ?? 'none';
            foreach ($this->itemCandidates($id, $lines, $type, (float) ($entry['v'] ?? 0), (int) ($entry['q'] ?? 1), $rate) as $candidate) {
                $candidates[] = $candidate;
            }
        }

        return $candidates;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array{0: string, 1: int}>
     */
    protected function itemCandidates(int $variant, array $lines, string $type, float $value, int $qty, float $rate): array
    {
        if ($type === 'none' || ! ($value > 0)) {
            return [];
        }

        $candidates = [];
        foreach ($lines as $line) {
            if ($line['variant'] !== $variant) {
                continue;
            }
            if ($type === 'percentage') {
                $unit = $line['unit'];
                $discountedUnit = (int) floor(($unit * (100 - $value)) / 100 + 1e-9 + 0.5);
                $amount = max(0, $unit - $discountedUnit) * $line['qty'] / 100;
            } else {
                $perUnit = ($value / max(1, $qty)) * $rate;
                $amount = min($perUnit, $line['unit'] / 100) * $line['qty'];
            }
            $cents = (int) floor(($amount + PHP_FLOAT_EPSILON) * 100 + 0.5);
            if ($cents > 0) {
                $candidates[] = [$line['id'], $cents];
            }
        }

        return $candidates;
    }

    /**
     * Shorthand for a cart line.
     *
     * @return array<string, mixed>
     */
    protected function line(string $id, int $variant, int $qty, int $unitCents, ?int $tag): array
    {
        return ['id' => $id, 'variant' => $variant, 'qty' => $qty, 'unit' => $unitCents, 'tag' => $tag];
    }

    /**
     * The savings summed over the four Combine Class discounts (each cart line can only be taken by one of them).
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, array<int, array<string, mixed>>>  $rules
     * @return array<string, int>
     */
    protected function runAllClasses(array $lines, array $rules, float $rate = 1.0): array
    {
        $total = [];
        foreach ([0, 1, 2, 3] as $class) {
            foreach ($this->runFunction($lines, $rules, $class, $rate) as $id => $cents) {
                $total[$id] = ($total[$id] ?? 0) + $cents;
            }
        }

        return $total;
    }
}
