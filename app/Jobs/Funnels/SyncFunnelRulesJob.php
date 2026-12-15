<?php

namespace App\Jobs\Funnels;

use App\Models\Funnels\Funnel;
use App\Services\Funnels\FunnelSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Writes one funnel's Variant Rules to Shopify (shared bundle discount, ADR 0032). It runs on the connection in
 * `bundles.funnel.rule_sync_connection`: `sync` (the default) runs it inside the request, so a failure reaches the
 * caller as before; a queue connection runs it in the background with retries. Either way the work is serialized per
 * shop and rebuilds the rules from the database, so a repeated or retried job is harmless.
 */
class SyncFunnelRulesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(public int $funnelId, public string $operation)
    {
        $this->onConnection(config('bundles.funnel.rule_sync_connection', 'sync'));
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function failed(Throwable $e): void
    {
        app(FunnelSyncService::class)->markFailed($this->funnelId, $e);
    }

    public function handle(FunnelSyncService $sync): void
    {
        // A deleted funnel is still processed: its rules have to come off its variants.
        $funnel = Funnel::withTrashed()->with('items')->find($this->funnelId);

        if ($funnel) {
            $sync->syncRules($funnel, $this->operation);
        }
    }
}
