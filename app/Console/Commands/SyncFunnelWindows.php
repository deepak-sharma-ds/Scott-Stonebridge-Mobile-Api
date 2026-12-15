<?php

namespace App\Console\Commands;

use App\Models\Funnels\Funnel;
use App\Services\Bundles\ShopifyBundleCredentials;
use App\Services\Funnels\FunnelDefaults;
use App\Services\Funnels\FunnelSyncService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Throwable;

/**
 * The Function cannot read the date, so a funnel's rules are on its variants only while the funnel is live (ADR 0032).
 * This command, scheduled every few minutes, rewrites the rules of active funnels whose start or end passed since
 * their last successful sync. A failed sync keeps its old last-synced time, so the next run retries it.
 */
class SyncFunnelWindows extends Command
{
    protected $signature = 'funnels:sync-windows
        {--shop= : Only the funnels of this shop domain (default: the configured shop)}';

    protected $description = 'Re-sync active funnels whose schedule window opened or closed since their last sync';

    public function handle(FunnelSyncService $sync): int
    {
        if (! FunnelDefaults::sharedDiscountMode()) {
            $this->line('Not in the shared discount mode: nothing to do.');

            return self::SUCCESS;
        }

        $shop = $this->option('shop') ?: app(ShopifyBundleCredentials::class)->shopDomain();
        $now = now();
        $due = Funnel::query()
            ->with('items')
            ->where('shop_domain', $shop)
            ->where('status', Funnel::ACTIVE)
            ->where(fn ($q) => $q->whereNotNull('settings->starts_at')->orWhereNotNull('settings->ends_at'))
            ->orderBy('id')
            ->get()
            ->filter(fn (Funnel $f) => $this->changedSince($f, $now));

        if ($due->isEmpty()) {
            $this->line('No funnel window changed.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach ($due as $funnel) {
            try {
                $sync->sync($funnel, 'window');
                $this->line("funnel {$funnel->id}: ok");
            } catch (Throwable $e) {
                $failed++;
                $this->error("funnel {$funnel->id}: failed - {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Its start or end lies between its last successful sync and now (never synced: due).
     */
    protected function changedSince(Funnel $funnel, Carbon $now): bool
    {
        $since = $funnel->last_synced_at;
        if (! $since) {
            return true;
        }

        foreach (['starts_at', 'ends_at'] as $key) {
            $at = $funnel->settings[$key] ?? null;
            if ($at && Carbon::parse($at)->between($since, $now)) {
                return true;
            }
        }

        return false;
    }
}
