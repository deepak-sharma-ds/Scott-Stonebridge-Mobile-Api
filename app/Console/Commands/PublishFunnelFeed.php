<?php

namespace App\Console\Commands;

use App\Models\Funnels\Funnel;
use App\Services\Funnels\FeedPublisher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Moves a shop to the Storefront Feed and keeps it true to the database (ADR 0033).
 *
 *  - default: a dry run listing the funnels the feed is missing, the stale and the extra entries, and the active
 *    funnels that cannot be published because their last sync failed;
 *  - `--apply`: publishes missing and stale entries, removes extra ones, writes the feed version, and removes the old
 *    single-value config metafield (safe to repeat; a second run changes nothing);
 *  - `--check`: the scheduled drift check. Repairs entries and writes the version only when something was wrong,
 *    logs what it repaired, and leaves the old metafield alone.
 */
class PublishFunnelFeed extends Command
{
    protected $signature = 'funnels:publish-feed
        {--apply : Repair the feed and remove the old config metafield}
        {--check : The scheduled drift check: repair entries quietly and log what was repaired}
        {--shop= : Only this shop domain (default: the configured shop)}';

    protected $description = 'Compare the storefront funnel feed with the database and repair it (dry run unless --apply or --check)';

    public function handle(FeedPublisher $feed): int
    {
        $shop = (string) ($this->option('shop') ?: config('bundles.shop_domain'));
        $check = (bool) $this->option('check');
        $apply = $check || (bool) $this->option('apply');

        try {
            $result = $feed->reconcile($shop, $apply);
        } catch (Throwable $e) {
            $this->error("The feed could not be repaired: {$e->getMessage()}");
            Log::error('Storefront feed drift check failed.', ['shop' => $shop, 'error' => $e->getMessage()]);

            return self::FAILURE;
        }

        if ($check) {
            if ($result['changed']) {
                Log::warning('Storefront feed drifted from the database and was repaired.', [
                    'shop' => $shop, 'missing' => $result['missing'], 'stale' => $result['stale'], 'extra' => $result['extra'],
                ]);
                $this->line('Repaired the feed.');
            }
            $this->reportUnsynced($result['unsynced']);

            return self::SUCCESS;
        }

        $this->report('Missing from the feed', $result['missing']);
        $this->report('Out of date', $result['stale']);
        $this->report('Should not be in the feed', $result['extra']);
        $this->reportUnsynced($result['unsynced']);

        if (! $apply) {
            $this->line($result['changed'] ? 'Dry run: nothing was changed. Run with --apply to repair the feed.' : 'The feed is up to date.');
            $this->line('The old config metafield is removed with --apply.');

            return $result['unsynced'] === [] ? self::SUCCESS : self::FAILURE;
        }

        try {
            $removed = $feed->removeLegacyConfig();
        } catch (Throwable $e) {
            $this->error("The old config metafield could not be removed: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Published %d, removed %d%s.',
            count($result['missing']) + count($result['stale']),
            count($result['extra']),
            $removed ? ', and removed the old config metafield' : '',
        ));

        return $result['unsynced'] === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<int, int>  $ids
     */
    protected function report(string $title, array $ids): void
    {
        $this->line($title.': '.($ids === [] ? 'none' : implode(', ', $ids)));
    }

    /**
     * Active funnels that are not in the feed because their sync did not succeed.
     *
     * @param  array<int, int>  $ids
     */
    protected function reportUnsynced(array $ids): void
    {
        foreach (Funnel::query()->whereIn('id', $ids)->orderBy('id')->get(['id', 'name', 'sync_status', 'last_sync_error']) as $funnel) {
            $this->warn("Not published, sync is {$funnel->sync_status}: funnel {$funnel->id} \"{$funnel->name}\" - ".($funnel->last_sync_error ?: 'no error recorded'));
        }
    }
}
