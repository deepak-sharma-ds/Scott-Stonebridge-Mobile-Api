<?php

namespace App\Console\Commands;

use App\Models\Funnels\Funnel;
use App\Services\Bundles\ShopifyApiException;
use App\Services\Funnels\FunnelSyncService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Marks every funnel that existed before the variant dropdown as `separate` (ADR 0031), so it keeps showing and
 * discounting one line per variant. A funnel with no stored `variant_selection` would otherwise read the
 * configured default for new funnels, which can be `dropdown`.
 *
 *   php artisan funnels:backfill-variant-selection --dry-run   # report only
 *   php artisan funnels:backfill-variant-selection             # write the setting, then resync the active funnels
 *
 * Only funnels with no stored value are touched (a funnel the merchant set to `dropdown` never is), so it is safe
 * to run again. Run it with the migration, before any resync.
 */
class BackfillFunnelVariantSelection extends Command
{
    protected $signature = 'funnels:backfill-variant-selection
        {--dry-run : Show what would change without saving or syncing}';

    protected $description = 'Set existing funnels to separate variant lines and resync the active ones';

    public function handle(FunnelSyncService $sync): int
    {
        $funnels = Funnel::query()->orderBy('id')->get()
            ->reject(fn (Funnel $funnel) => array_key_exists('variant_selection', (array) $funnel->settings));

        if ($funnels->isEmpty()) {
            $this->info('Every funnel already has a variant selection.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $report = [];

        foreach ($funnels as $funnel) {
            if (! $dryRun) {
                // Only the setting changes: keep the funnel's updated time (the list is sorted by it).
                $funnel->timestamps = false;
                $funnel->forceFill(['settings' => [...(array) $funnel->settings, 'variant_selection' => Funnel::VARIANTS_SEPARATE]])->saveQuietly();
            }

            $report[$funnel->id] = [$funnel->id, $funnel->name, $funnel->status, ($dryRun ? 'would set' : 'set').' separate'];
        }

        $failed = false;
        $errors = 0;
        foreach ($funnels->filter->isActive() as $funnel) {
            if ($dryRun) {
                $report[$funnel->id][3] .= ', would resync';

                continue;
            }

            if ($failed) {
                $report[$funnel->id][3] .= ', resync skipped (Shopify could not be reached)';

                continue;
            }

            try {
                $sync->sync($funnel->fresh('items'), 'resync');
                $report[$funnel->id][3] .= ', resynced';
            } catch (Throwable $e) {
                $report[$funnel->id][3] .= ', resync FAILED: '.$e->getMessage();
                $failed = $e instanceof ShopifyApiException && str_starts_with($e->getMessage(), 'Could not reach Shopify');
                $errors++;
            }
        }

        $this->table(['Funnel', 'Name', 'Status', 'Action'], array_values($report));

        if ($dryRun) {
            $this->info('Dry run: nothing was saved or synced.');

            return self::SUCCESS;
        }

        if ($errors > 0) {
            $this->warn("{$errors} funnel(s) could not be resynced. The setting is saved; run `php artisan funnels:resync` once Shopify is reachable.");

            return self::FAILURE;
        }

        $this->info($funnels->count().' funnel(s) set to separate.');

        return self::SUCCESS;
    }
}
