<?php

namespace App\Services\Bundles;

use App\Models\Bundles\BundleMapPrice;
use Illuminate\Support\Facades\DB;

/**
 * Finds the MAP price of a Shopify variant (ADR 0029): the variant ID is the primary identity,
 * the SKU the fallback. A row that has its own variant ID is never used for another variant
 * through its SKU; only SKU-only rows apply to every variant sharing that SKU.
 */
class MapPriceLookup
{
    public const SOURCE_VARIANT = 'variant';

    public const SOURCE_SKU = 'sku';

    /**
     * @param  array<int|string, array{variant_id: string, sku?: ?string}>  $variants  resolved variants (BundleCatalogService)
     * @return array<string, array{map_price: float, source: string}> keyed by variant ID; variants with no MAP are absent
     */
    public function forVariants(array $variants): array
    {
        $variantIds = array_values(array_unique(array_filter(array_column($variants, 'variant_id'))));
        $skus = array_values(array_unique(array_map('mb_strtolower', array_filter(array_column($variants, 'sku')))));

        if (! $variantIds) {
            return [];
        }

        // SKUs are compared case-insensitively on every database.
        $rows = BundleMapPrice::query()
            ->where(fn ($q) => $q
                ->whereIn('variant_id', $variantIds)
                ->orWhere(fn ($q) => $q->whereNull('variant_id')->whereIn(DB::raw('LOWER(sku)'), $skus)))
            ->get();

        $byVariant = $rows->whereNotNull('variant_id')->keyBy('variant_id');
        $bySku = $rows->whereNull('variant_id')->keyBy(fn ($row) => mb_strtolower((string) $row->sku));

        $result = [];
        foreach ($variants as $variant) {
            $id = $variant['variant_id'] ?? null;
            if (! $id) {
                continue;
            }

            if ($row = $byVariant->get($id)) {
                $result[$id] = ['map_price' => (float) $row->map_price, 'source' => self::SOURCE_VARIANT];
            } elseif (($sku = $variant['sku'] ?? null) && ($row = $bySku->get(mb_strtolower($sku)))) {
                $result[$id] = ['map_price' => (float) $row->map_price, 'source' => self::SOURCE_SKU];
            }
        }

        return $result;
    }
}
