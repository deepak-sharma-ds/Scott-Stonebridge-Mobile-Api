<?php

namespace App\Services\Bundles;

use App\Models\Bundles\BundleMapPrice;
use InvalidArgumentException;
use League\Csv\Reader;

/**
 * Imports MAP prices from a CSV with header columns: map_price, plus sku and/or variant_id, optional notes.
 * A row with a variant ID is matched by it (numeric or gid://); otherwise by SKU.
 */
class MapPriceImporter
{
    public function __construct(protected MapPriceCheck $check) {}

    /**
     * A Shopify variant ID as a GID: "123" and "gid://shopify/ProductVariant/123" both give the GID; blank gives null.
     */
    public static function variantGid(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        return ctype_digit($value) ? "gid://shopify/ProductVariant/{$value}" : $value;
    }

    /**
     * @return array{imported: int, skipped: int[], rejected: array<int, string>}
     *                                                                            skipped = CSV line numbers with no SKU or variant ID, or a bad number;
     *                                                                            rejected = line => reason (SKU or variant not in Shopify, or MAP above its Shopify price)
     */
    public function import(string $path): array
    {
        $csv = Reader::from($path, 'r');
        $csv->setHeaderOffset(0);

        $header = array_map(fn ($h) => strtolower(trim($h)), $csv->getHeader());
        if (! in_array('map_price', $header, true) || (! in_array('sku', $header, true) && ! in_array('variant_id', $header, true))) {
            throw new InvalidArgumentException('The CSV must have a "map_price" column and a "sku" or "variant_id" column.');
        }

        $skipped = [];
        $bySku = [];
        $byVariant = [];
        foreach ($csv->getRecords() as $offset => $record) {
            $row = array_change_key_case(array_combine(array_map('trim', array_keys($record)), $record));
            $sku = trim((string) ($row['sku'] ?? ''));
            $variantId = static::variantGid($row['variant_id'] ?? null);
            $price = str_replace(['$', ',', '₹'], '', trim((string) ($row['map_price'] ?? '')));

            if (($sku === '' && $variantId === null) || ! is_numeric($price) || $price < 0) {
                $skipped[] = $offset + 1;

                continue;
            }

            $entry = ['line' => $offset + 1, 'price' => $price, 'notes' => $row['notes'] ?? null];
            if ($variantId !== null) {
                $byVariant[] = $entry + ['variant_id' => $variantId, 'sku' => $sku];
            } else {
                $bySku[] = $entry + ['sku' => $sku];
            }
        }

        // Check every row against Shopify (one lookup each for variants and SKUs); a repeated SKU is checked per row.
        $variantResult = $this->check->checkVariantRows(array_map(fn ($r) => ['variant_id' => $r['variant_id'], 'price' => $r['price']], $byVariant));
        $skuResult = $this->check->checkRows(array_map(fn ($r) => ['sku' => $r['sku'], 'price' => $r['price']], $bySku));

        $imported = 0;
        $rejected = [];

        foreach ($byVariant as $i => $row) {
            if ($error = $variantResult['errors'][$i] ?? null) {
                $rejected[$row['line']] = "{$row['variant_id']}: {$error}";

                continue;
            }
            $variant = $variantResult['variants'][$i];
            BundleMapPrice::saveEntry($variant + [
                'map_price' => $row['price'], 'notes' => $row['notes'], 'updated_by' => auth()->id(),
            ]);
            $imported++;
        }

        foreach ($bySku as $i => $row) {
            if ($error = $skuResult['errors'][$i] ?? null) {
                $rejected[$row['line']] = "{$row['sku']}: {$error}";

                continue;
            }
            $variant = $skuResult['variants'][$i] ?? null;
            BundleMapPrice::saveEntry([
                'variant_id' => $variant['variant_id'] ?? null,
                'product_id' => $variant['product_id'] ?? null,
                'label' => $variant['label'] ?? null,
                'sku' => $skuResult['skus'][$i] ?? $row['sku'],
                'map_price' => $row['price'],
                'notes' => $row['notes'],
                'updated_by' => auth()->id(),
            ], $variant !== null);
            $imported++;
        }

        ksort($rejected);

        return ['imported' => $imported, 'skipped' => $skipped, 'rejected' => $rejected];
    }

    public static function summary(array $result): string
    {
        $message = "{$result['imported']} MAP prices imported.";
        if ($result['skipped']) {
            $message .= ' Skipped rows with no SKU or variant ID, or a bad MAP price: '.implode(', ', array_slice($result['skipped'], 0, 20)).(count($result['skipped']) > 20 ? '…' : '');
        }
        if ($rejected = $result['rejected'] ?? []) {
            $lines = array_keys($rejected);
            $message .= ' Rejected (unknown SKU or variant, or MAP above the Shopify price), rows: '.implode(', ', array_slice($lines, 0, 20)).(count($lines) > 20 ? '…' : '').'.';
        }

        return $message;
    }
}
