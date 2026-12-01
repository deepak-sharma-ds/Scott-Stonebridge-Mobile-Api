<?php

namespace App\Http\Controllers\ShopifyApp;

use App\Http\Controllers\Controller;
use App\Models\Bundles\BundleMapPrice;
use App\Services\Bundles\MapPriceCheck;
use App\Services\Bundles\MapPriceImporter;
use App\Services\Bundles\ShopifyUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class MapPriceApiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $prices = BundleMapPrice::query()
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w
                ->where('sku', 'like', '%'.$request->q.'%')
                ->orWhere('label', 'like', '%'.$request->q.'%')))
            ->orderBy('sku')
            ->orderBy('label')
            ->paginate(50);

        return response()->json([
            'data' => $prices->getCollection()->map(fn ($m) => Presenter::mapPrice($m))->all(),
            'meta' => ['page' => $prices->currentPage(), 'last_page' => $prices->lastPage(), 'total' => $prices->total()],
            'settings' => [
                'enforce' => (bool) config('bundles.map.enforce'),
                'require_all_skus' => (bool) config('bundles.map.require_all_skus'),
            ],
        ]);
    }

    public function store(Request $request, MapPriceCheck $check): JsonResponse
    {
        $data = $this->validated($request);
        [$blocked, $entry, $stamped] = $this->resolveEntry($check, $data);
        if ($blocked) {
            return $blocked;
        }
        $price = BundleMapPrice::saveEntry($entry, $stamped);

        return response()->json(['message' => "MAP price saved for {$this->name($price)}.", 'warning' => '', 'data' => Presenter::mapPrice($price)]);
    }

    public function update(Request $request, BundleMapPrice $mapPrice, MapPriceCheck $check): JsonResponse
    {
        $data = $this->validated($request, $mapPrice);
        [$blocked, $entry] = $this->resolveEntry($check, $data);
        if ($blocked) {
            return $blocked;
        }

        // A SKU that resolved to one variant can land on a variant another entry already covers.
        if ($entry['variant_id'] && BundleMapPrice::where('variant_id', $entry['variant_id'])->whereKeyNot($mapPrice->id)->exists()) {
            return response()->json([
                'message' => 'Check the SKU.',
                'errors' => [isset($data['variant_id']) ? 'variant_id' : 'sku' => ['Another MAP entry already uses this variant.']],
            ], 422);
        }
        $mapPrice->update($entry);

        return response()->json(['message' => "MAP price updated for {$this->name($mapPrice)}.", 'warning' => '', 'data' => Presenter::mapPrice($mapPrice)]);
    }

    /**
     * The variant or SKU must exist in Shopify and the MAP can't be above its price; errors show under the field.
     * A variant ID wins over a SKU. A SKU that points at exactly one variant also stamps that variant on the row.
     *
     * @return array{0: ?JsonResponse, 1: array, 2: bool} 1 = the row to save, 2 = whether the variant came from a SKU
     */
    protected function resolveEntry(MapPriceCheck $check, array $data): array
    {
        $byVariant = ! empty($data['variant_id']);
        $row = ['price' => $data['map_price']] + ($byVariant ? ['variant_id' => $data['variant_id']] : ['sku' => $data['sku']]);

        try {
            $result = $byVariant ? $check->checkVariantRows([$row]) : $check->checkRows([$row]);
        } catch (ShopifyUnavailable $e) {
            return [response()->json(['message' => $e->getMessage()], 503), [], false];
        }

        if ($error = $result['errors'][0] ?? null) {
            $field = $result['fields'][0] ?? 'map_price';

            return [response()->json([
                'message' => ['sku' => 'Check the SKU.', 'variant_id' => 'Check the product.'][$field] ?? 'Check the MAP price.',
                'errors' => [$field => [$error]],
            ], 422), [], false];
        }

        $variant = $result['variants'][0] ?? null;
        $entry = [
            'variant_id' => $variant['variant_id'] ?? null,
            'product_id' => $variant['product_id'] ?? null,
            'label' => $variant['label'] ?? null,
            'sku' => $byVariant ? $variant['sku'] : ($result['skus'][0] ?? $data['sku']),
            'map_price' => $data['map_price'],
            'notes' => $data['notes'] ?? null,
            'updated_by' => auth()->id(),
        ];

        return [null, $entry, ! $byVariant && $variant !== null];
    }

    protected function name(BundleMapPrice $price): string
    {
        return $price->sku ?: ($price->label ?: (string) $price->variant_id);
    }

    public function destroy(BundleMapPrice $mapPrice): JsonResponse
    {
        $mapPrice->delete();

        return response()->json(['message' => "MAP price for {$this->name($mapPrice)} removed."]);
    }

    public function import(Request $request, MapPriceImporter $importer): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:2048']]);

        try {
            $result = $importer->import($request->file('file')->getRealPath());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (ShopifyUnavailable $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        } catch (Throwable $e) {
            return response()->json(['message' => 'Import failed: '.Str::squish($e->getMessage())], 422);
        }

        return response()->json(['message' => MapPriceImporter::summary($result)] + $result);
    }

    /**
     * Sample file for "Import CSV": the exact columns the importer reads, with example rows.
     */
    public function sample(): StreamedResponse
    {
        $rows = [
            ['sku', 'variant_id', 'map_price', 'notes'],
            ['POMOZM1', '', '230.00', 'Example by SKU: Ozempic 1 mg'],
            ['GNUR', '', '3.50', 'Example by SKU: Nurofen For Children 100ml'],
            ['', '49876543210123', '95.00', 'Example by variant ID (for a product with no SKU). If both are given the variant ID wins'],
        ];

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            foreach ($rows as $row) {
                fputcsv($out, $row, ',', '"', '');
            }
            fclose($out);
        }, 'map-prices-sample.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    protected function validated(Request $request, ?BundleMapPrice $existing = null): array
    {
        $request->merge([
            'sku' => trim((string) $request->input('sku')),
            'variant_id' => MapPriceImporter::variantGid($request->input('variant_id')),
        ]);

        $variantUnique = Rule::unique('bundle_map_prices', 'variant_id');
        $skuUnique = Rule::unique('bundle_map_prices', 'sku')->whereNull('variant_id');
        if ($existing) {
            $variantUnique->ignore($existing->id);
            $skuUnique->ignore($existing->id);
        }

        return $request->validate([
            'variant_id' => ['nullable', 'required_without:sku', 'string', 'max:255', 'starts_with:gid://shopify/ProductVariant/', $variantUnique],
            'sku' => array_filter(['nullable', 'required_without:variant_id', 'string', 'max:255', $existing ? $skuUnique : null]),
            'map_price' => ['required', 'numeric', 'min:0', 'max:99999'],
            'notes' => ['nullable', 'string', 'max:255'],
        ], [
            'variant_id.unique' => 'Another MAP entry already uses this variant.',
            'variant_id.starts_with' => 'Pick a product variant.',
            'variant_id.required_without' => 'Pick a product variant or enter a SKU.',
            'sku.unique' => 'Another MAP entry already uses this SKU.',
            'sku.required_without' => 'Enter a SKU or pick a product variant.',
        ]);
    }
}
