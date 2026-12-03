<?php

namespace App\Services\Bundles;

use App\Models\Bundles\Bundle;
use App\Models\Bundles\BundleComponent;
use App\Models\Bundles\BundleSyncLog;
use App\Models\Funnels\Funnel;
use App\Models\Funnels\FunnelItem;
use App\Services\Funnels\FunnelDefaults;
use App\Services\Funnels\FunnelTrackingService;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Keeps bundles honest when products change in Shopify outside the app.
 * Nothing is changed in Shopify here; affected bundles are flagged for PKB to review.
 */
class BundleWebhookService
{
    public function __construct(protected ShopifyAdminClient $client) {}

    public function handle(string $topic, array $payload): void
    {
        if (empty($payload['id'])) {
            return;
        }

        $productGid = str_starts_with($topic, 'products/') ? Gid::make('Product', $payload['id']) : '';

        if (str_starts_with($topic, 'products/')) {
            $this->flagFunnels($topic, $productGid, $payload);
        }

        match ($topic) {
            'products/update' => $this->productUpdated($productGid, $payload),
            'products/delete' => $this->productDeleted($productGid),
            'orders/create' => app(FunnelTrackingService::class)->recordOrder($payload),
            default => null,
        };
    }

    protected function productUpdated(string $productGid, array $payload): void
    {
        // A bundle parent product edited directly in the Shopify admin.
        foreach (Bundle::where('shopify_product_id', $productGid)->get() as $bundle) {
            $expected = $bundle->isActive() ? 'active' : 'draft';
            $actual = $payload['status'] ?? $expected;
            // Webhooks can arrive late (e.g. the "draft" event from our own create step lands after
            // we've activated the product), so confirm against the live status before flagging.
            if ($actual !== $expected && $this->liveStatus($productGid) !== $expected) {
                $this->flag($bundle, "Bundle product status was changed to \"{$actual}\" in Shopify admin (app expects \"{$expected}\").");
            }
        }

        // A component product changed.
        $variants = collect($payload['variants'] ?? [])->keyBy(fn ($v) => Gid::make('ProductVariant', $v['id']));
        $components = BundleComponent::with('bundle')->where('shopify_product_id', $productGid)->get();

        foreach ($components as $component) {
            if (! $component->bundle) {
                continue;
            }

            $variant = $variants->get($component->shopify_variant_id);
            $reasons = [];

            if (! $variant) {
                $reasons[] = "Component variant for {$component->display_title} was removed.";
            } else {
                if (($variant['sku'] ?? null) !== $component->sku) {
                    $reasons[] = "SKU of {$component->display_title} changed from {$component->sku} to ".(($variant['sku'] ?? null) ?: '(none)').'.';
                }
                if (round((float) ($variant['price'] ?? 0), 2) !== round((float) $component->unit_price, 2)) {
                    $reasons[] = "Price of {$component->display_title} changed from {$component->unit_price} to {$variant['price']}. Review bundle price, savings and MAP.";
                }
            }

            if (($payload['status'] ?? 'active') !== 'active') {
                $reasons[] = "{$component->product_title} is now {$payload['status']} in Shopify.";
            }

            if ($reasons) {
                $this->flag($component->bundle, implode(' ', $reasons));
            }
        }
    }

    protected function productDeleted(string $productGid): void
    {
        foreach (Bundle::where('shopify_product_id', $productGid)->get() as $bundle) {
            $bundle->update([
                'status' => Bundle::STATUS_PAUSED,
                'sync_status' => Bundle::SYNC_FAILED,
                'shopify_product_id' => null,
                'shopify_variant_id' => null,
                'last_sync_error' => 'Bundle product was deleted in Shopify.',
            ]);
            $this->flag($bundle, 'Bundle product was deleted in Shopify. Use "Sync to Shopify" to recreate it.');
        }

        $components = BundleComponent::with('bundle')->where('shopify_product_id', $productGid)->get();
        foreach ($components as $component) {
            if ($component->bundle) {
                $this->flag($component->bundle, "Component {$component->display_title} was deleted in Shopify.");
            }
        }
    }

    /**
     * Funnels whose offer products changed: deleted product/variant or a price change (MAP re-check).
     * Only the review flag changes, never the funnel's items (ADR 0031).
     */
    protected function flagFunnels(string $topic, string $productGid, array $payload): void
    {
        $items = FunnelItem::with('funnel')->where('product_id', $productGid)->get();
        $variants = collect($payload['variants'] ?? [])->keyBy(fn ($v) => Gid::make('ProductVariant', $v['id']));

        foreach ($items->groupBy('funnel_id') as $siblings) {
            $funnel = $siblings->first()->funnel;
            if (! $funnel) {
                continue;
            }

            // A product with several variants in a dropdown funnel is one line; losing one variant is not losing the line.
            $grouped = $siblings->count() > 1
                && FunnelDefaults::merge('settings', $funnel->settings)['variant_selection'] === Funnel::VARIANTS_DROPDOWN;

            $reasons = $siblings
                ->map(fn (FunnelItem $item) => $this->funnelItemReason($topic, $item, $siblings, $variants, $grouped))
                ->filter()
                ->values();

            if ($reasons->isNotEmpty()) {
                $funnel->update([
                    'needs_review' => true,
                    // One line keeps one reason (the last, as before); a dropdown line lists each distinct one.
                    'review_reason' => $grouped ? $reasons->unique()->implode(' ') : $reasons->last(),
                ]);
            }
        }
    }

    /**
     * Why one offer item needs a look after a product webhook, or null when nothing it depends on changed.
     *
     * @param  Collection<int, FunnelItem>  $siblings  this funnel's items of the same product
     * @param  Collection<string, array<string, mixed>>  $variants  the product's variants in the payload, by variant GID
     * @param  bool  $grouped  the item is one of several variants of a dropdown line
     */
    protected function funnelItemReason(string $topic, FunnelItem $item, Collection $siblings, Collection $variants, bool $grouped): ?string
    {
        if ($topic === 'products/delete') {
            return $grouped
                ? "Offer product {$item->product_title} was deleted in Shopify, so none of its variants remain."
                : "Offer product {$item->title} was deleted in Shopify.";
        }

        if (! $variants->has($item->variant_id)) {
            $reason = "Offer variant {$item->title} was removed in Shopify.";
            if (! $grouped) {
                return $reason;
            }

            $remaining = $siblings->filter(fn (FunnelItem $other) => $other->isNot($item) && $variants->has($other->variant_id))->count();
            $reason .= $remaining > 0
                ? " {$remaining} other variant(s) of {$item->product_title} remain."
                : " No other variants of {$item->product_title} remain.";

            return $item->is_default && $remaining > 0
                ? "{$reason} It was the default, so the first available variant is shown instead."
                : $reason;
        }

        if (round((float) ($variants[$item->variant_id]['price'] ?? 0), 2) !== round((float) $item->price, 2)) {
            return "Price of {$item->title} changed from {$item->price} to {$variants[$item->variant_id]['price']}. Check the discount and MAP.";
        }

        return null;
    }

    protected function liveStatus(string $productGid): ?string
    {
        try {
            $data = $this->client->query('query($id: ID!) { product(id: $id) { status } }', ['id' => $productGid]);

            return isset($data['product']['status']) ? strtolower($data['product']['status']) : null;
        } catch (Throwable) {
            return null; // can't confirm -> flag, to be safe
        }
    }

    protected function flag(Bundle $bundle, string $reason): void
    {
        $bundle->update(['needs_review' => true, 'review_reason' => $reason]);

        BundleSyncLog::create([
            'bundle_id' => $bundle->id,
            'operation' => 'webhook',
            'status' => 'failed',
            'error' => $reason,
        ]);
    }
}
