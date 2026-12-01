<?php

namespace App\Models\Bundles;

use Illuminate\Database\Eloquent\Model;

class BundleMapPrice extends Model
{
    protected $fillable = [
        'variant_id',
        'product_id',
        'label',
        'sku',
        'map_price',
        'notes',
        'updated_by',
    ];

    protected $casts = [
        'map_price' => 'decimal:2',
    ];

    /**
     * Create or update the entry for a variant (matched by variant ID) or for a SKU.
     * A SKU that resolved to exactly one variant ($stampedFromSku) updates the row of that variant,
     * or else the SKU-only row of that SKU, so the row is stamped instead of duplicated.
     *
     * @param  array{variant_id?: ?string, product_id?: ?string, label?: ?string, sku?: ?string, map_price: float|string, notes?: ?string, updated_by?: mixed}  $entry
     */
    public static function saveEntry(array $entry, bool $stampedFromSku = false): self
    {
        $entry += ['variant_id' => null, 'product_id' => null, 'label' => null, 'sku' => null];
        $skuOnly = fn () => static::query()->where('sku', $entry['sku'])->whereNull('variant_id')->first();

        $row = $entry['variant_id'] ? static::query()->where('variant_id', $entry['variant_id'])->first() : null;
        if (! $row && (! $entry['variant_id'] || $stampedFromSku)) {
            $row = $skuOnly();
        }

        $row ??= new static;
        $row->fill($entry)->save();

        return $row;
    }

    public function setSkuAttribute($value): void
    {
        $this->attributes['sku'] = $value === null ? null : trim((string) $value);
    }
}
