<?php

namespace App\Console\Commands;

use App\Models\Bundles\BundleMapPrice;
use App\Services\Bundles\BundleCatalogService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Gives existing SKU-only MAP prices their Shopify variant ID, product ID and label.
 *
 *   php artisan bundles:backfill-map-variants --dry-run   # report only
 *   php artisan bundles:backfill-map-variants             # stamp rows whose SKU is exactly one variant
 *
 * A SKU shared by several variants, or missing in Shopify, is reported and left alone (the SKU fallback
 * keeps working for it). The SKU and the MAP price are never changed.
 */
class BackfillMapVariants extends Command
{
    protected $signature = 'bundles:backfill-map-variants
        {--dry-run : Show what would change without saving}';

    protected $description = 'Add the Shopify variant ID to MAP prices that only have a SKU';

    public function handle(BundleCatalogService $catalog): int
    {
        $rows = BundleMapPrice::query()->whereNull('variant_id')->whereNotNull('sku')->where('sku', '!=', '')->orderBy('id')->get();
        if ($rows->isEmpty()) {
            $this->info('No SKU-only MAP prices to backfill.');

            return self::SUCCESS;
        }

        // Look everything up first so an unreachable Shopify leaves the table untouched.
        $found = [];
        try {
            foreach ($rows->pluck('sku')->chunk(100) as $skus) {
                $found += $catalog->variantsBySku($skus->all());
            }
        } catch (Throwable $e) {
            $this->error("Couldn't reach Shopify, so nothing was changed: {$e->getMessage()}");

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $claimed = BundleMapPrice::query()->whereNotNull('variant_id')->pluck('variant_id')->flip()->all();
        $report = [];
        $stamps = [];

        foreach ($rows as $row) {
            $matches = $found[mb_strtolower(trim($row->sku))] ?? [];

            if (count($matches) === 0) {
                $report[] = [$row->id, $row->sku, 'not found in Shopify (or archived), left unchanged'];
            } elseif (count($matches) > 1) {
                $report[] = [$row->id, $row->sku, 'ambiguous: '.count($matches).' variants share this SKU, left unchanged'];
            } elseif (isset($claimed[$matches[0]['variant_id'] ?? ''])) {
                $report[] = [$row->id, $row->sku, 'skipped: that variant already has its own MAP entry'];
            } else {
                $variant = $matches[0];
                $claimed[$variant['variant_id']] = true;
                $stamps[$row->id] = ['variant_id' => $variant['variant_id'], 'product_id' => $variant['product_id'], 'label' => $variant['label']];
                $report[] = [$row->id, $row->sku, ($dryRun ? 'would stamp ' : 'stamped ').$variant['label']];
            }
        }

        if (! $dryRun && $stamps) {
            DB::transaction(function () use ($stamps) {
                foreach ($stamps as $id => $values) {
                    // Raw update: the row's own timestamps, SKU and MAP price stay as they were.
                    BundleMapPrice::query()->whereKey($id)->update($values);
                }
            });
        }

        $this->table(['ID', 'SKU', 'Result'], $report);
        $this->info(($dryRun ? 'Dry run: ' : '').count($stamps).' of '.$rows->count().' rows '.($dryRun ? 'can be stamped.' : 'stamped.'));

        return self::SUCCESS;
    }
}
