<?php

namespace App\Console\Commands;

use App\Models\Funnels\Funnel;
use App\Services\Funnels\VariantRuleBuilder;
use Illuminate\Console\Command;

/**
 * Read-only report for the shared bundle discount (ADR 0032): how many active funnels share each offer variant
 * and how large each variant's rule list would be, against the budget. Run it on staging or production before the
 * cutover. It reads the database only and works in every discount mode.
 */
class VariantRuleSizes extends Command
{
    protected $signature = 'funnels:variant-rule-sizes
        {--shop= : Only the funnels of this shop domain}
        {--top=10 : How many of the largest variants to list}';

    protected $description = 'Report how many active funnels share each variant and the size of its rule list (read-only)';

    public function handle(VariantRuleBuilder $builder): int
    {
        $funnels = Funnel::query()
            ->with('items')
            ->where('status', Funnel::ACTIVE)
            ->when($this->option('shop'), fn ($q, $shop) => $q->where('shop_domain', $shop))
            ->orderBy('id')
            ->get();

        $max = VariantRuleBuilder::maxBytes();
        $this->info('Active funnels: '.$funnels->count());

        $rules = $builder->forFunnels($funnels, null, true);
        if (! $rules) {
            $this->line('No variant has a rule (no active funnel has a discount).');

            return self::SUCCESS;
        }

        $rows = collect($rules)
            ->map(fn ($entries, $variantId) => [
                'variant' => $variantId,
                'funnels' => count($entries),
                'bytes' => strlen($builder->encode($entries)),
            ])
            ->sortByDesc('bytes')
            ->values();

        $this->line(sprintf(
            'Variants with rules: %d. Funnels per variant: max %d, average %s.',
            $rows->count(),
            $rows->max('funnels'),
            number_format($rows->avg('funnels'), 1),
        ));
        $this->line(sprintf('Budget per variant: %s bytes. Largest rule list: %s bytes.', number_format($max), number_format($rows->max('bytes'))));

        $over = $rows->where('bytes', '>', $max)->count();
        $over
            ? $this->warn("Variants over the budget: {$over}")
            : $this->info('Variants over the budget: 0');

        $this->table(['Variant', 'Funnels', 'Bytes'], $rows->take(max(1, (int) $this->option('top')))->map(fn ($r) => [$r['variant'], $r['funnels'], $r['bytes']])->all());

        return self::SUCCESS;
    }
}
