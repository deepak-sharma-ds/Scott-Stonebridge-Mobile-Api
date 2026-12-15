<?php

namespace App\Console\Commands;

use App\Models\Funnels\Funnel;
use App\Models\Funnels\FunnelItem;
use App\Models\Funnels\SharedBundleDiscount;
use App\Services\Funnels\FunnelDefaults;
use App\Services\Funnels\FunnelSyncService;
use App\Services\Funnels\SharedDiscountService;
use App\Services\Funnels\VariantRuleBuilder;
use Illuminate\Console\Command;
use Throwable;

/**
 * Moves the funnels from one automatic discount each to the shared discounts with Variant Rules (ADR 0032).
 *
 *   php artisan funnels:cutover-shared-discount                 # dry run: report only
 *   php artisan funnels:cutover-shared-discount --apply         # needs BUNDLE_DISCOUNT_MODE=shared
 *
 * Order: check the shared discounts fit, remove the old per-funnel discounts (only ids recorded on funnels), then
 * create the shared discounts and write the rules of every active funnel, one after another. Safe to run twice.
 */
class CutoverSharedDiscount extends Command
{
    protected $signature = 'funnels:cutover-shared-discount
        {--apply : Do it (the default only reports)}
        {--shop= : Only the funnels of this shop domain (default: the configured shop)}';

    protected $description = 'Move active funnels from per-funnel automatic discounts to the shared bundle discounts';

    public function handle(FunnelSyncService $sync, SharedDiscountService $shared, VariantRuleBuilder $builder): int
    {
        $apply = (bool) $this->option('apply');
        if ($apply && config('bundles.discount_mode') !== 'shared') {
            $this->error('Set BUNDLE_DISCOUNT_MODE=shared first, so saves made during and after the cutover do not create per-funnel discounts again.');

            return self::FAILURE;
        }

        $shop = $this->option('shop') ?: (string) config('bundles.shop_domain');
        $funnels = Funnel::query()->with('items')->where('shop_domain', $shop)->orderBy('id')->get();

        $legacy = $funnels->filter(fn (Funnel $f) => ! empty($f->discount_ids));
        $legacyIds = $legacy->sum(fn (Funnel $f) => count($f->discount_ids));
        $active = $funnels->filter(fn (Funnel $f) => $f->isActive() && $this->hasDiscountLine($f));

        $existing = SharedBundleDiscount::query()->where('shop_domain', $shop)->pluck('combine_class')->all();
        $classes = $active->map(fn (Funnel $f) => VariantRuleBuilder::combineClass(FunnelDefaults::merge('settings', $f->settings)))->unique()->values();
        $toCreate = $classes->reject(fn (int $class) => in_array($class, $existing, true))->values();

        $rules = $builder->forFunnels($active, null, true);
        $max = VariantRuleBuilder::maxBytes();
        $over = collect($rules)
            ->map(fn ($entries, $variantId) => ['variant' => $variantId, 'bytes' => strlen($builder->encode($entries)), 'funnels' => implode(',', array_column($entries, 'f'))])
            ->filter(fn ($row) => $row['bytes'] > $max)
            ->values();

        $this->info(($apply ? 'Applying' : 'Dry run').' for '.$shop);
        $this->line(sprintf('Old per-funnel discounts to remove: %d (funnels: %s)', $legacyIds, $legacy->pluck('id')->implode(', ') ?: 'none'));
        $this->line(sprintf('Shared discounts to create: %d (classes: %s)', $toCreate->count(), $toCreate->implode(', ') ?: 'none'));
        $this->line(sprintf('Variants to write: %d (%d write calls of up to 25)', count($rules), (int) ceil(count($rules) / 25)));
        if ($over->isNotEmpty()) {
            $this->warn(sprintf('Variants over the %d byte budget (their funnels will fail):', $max));
            $this->table(['Variant', 'Bytes', 'Funnels'], $over->all());
        } else {
            $this->line('Variants over the budget: 0');
        }

        $limit = (int) config('bundles.automatic_discount_limit', 25);
        $fits = true;
        // Only when something would be removed or created, so a finished cutover makes no Shopify call.
        if ($legacyIds || $toCreate->isNotEmpty()) {
            try {
                $count = $shared->activeAutomaticCount();
            } catch (Throwable $e) {
                $this->error('Could not read the store\'s active automatic discounts: '.$e->getMessage());

                return self::FAILURE;
            }
            $after = $count - $legacyIds + $toCreate->count();
            $fits = $after <= $limit;
            $this->line(sprintf('Active automatic discounts now: %d of %d; after the cutover: %d. %s', $count, $limit, $after, $fits ? 'It fits.' : 'It does NOT fit.'));
        }

        if (! $apply) {
            $this->comment('Nothing was changed. Run with --apply to do it.');

            return $fits ? self::SUCCESS : self::FAILURE;
        }
        if (! $fits) {
            $this->error('The shared discounts do not fit, even after the old ones are removed. Deactivate other automatic discounts in Shopify first. Nothing was changed.');

            return self::FAILURE;
        }

        $failed = 0;
        $removed = 0;
        foreach ($legacy as $funnel) {
            try {
                $count = count($funnel->discount_ids);
                $sync->removeLegacyDiscounts($funnel);
                $removed += $count;
            } catch (Throwable $e) {
                $this->error("Stopped: could not remove the discounts of funnel {$funnel->id}: {$e->getMessage()}");

                return self::FAILURE;
            }
        }

        $synced = 0;
        $skipped = 0;
        foreach ($active as $funnel) {
            if ($this->isDone($funnel, $legacy)) {
                $skipped++;

                continue;
            }
            try {
                $sync->syncRules($funnel->fresh('items'), 'cutover');
                $synced++;
                $this->line("  funnel {$funnel->id}: ok");
            } catch (Throwable $e) {
                $failed++;
                $this->error("  funnel {$funnel->id}: failed - {$e->getMessage()}");
            }
        }

        $this->info(sprintf('Removed %d old discount(s), synced %d funnel(s), skipped %d, failed %d.', $removed, $synced, $skipped, $failed));
        if ($failed) {
            $this->warn('Run this command again, or use "Sync to Shopify" on a funnel, to retry the failed ones.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    protected function hasDiscountLine(Funnel $funnel): bool
    {
        return $funnel->items->contains(fn ($i) => $i->discount_type !== FunnelItem::NONE);
    }

    /**
     * Already on the shared discounts: synced, holding rules, and its old discounts were not just removed.
     */
    protected function isDone(Funnel $funnel, $legacy): bool
    {
        return $funnel->sync_status === 'synced'
            && ! empty($funnel->synced_variant_ids)
            && ! $legacy->contains('id', $funnel->id);
    }
}
