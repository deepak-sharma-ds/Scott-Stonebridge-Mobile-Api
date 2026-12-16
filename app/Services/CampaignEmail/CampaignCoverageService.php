<?php

declare(strict_types=1);

namespace App\Services\CampaignEmail;

use App\Models\CampaignProduct;
use App\Models\Funnels\Funnel;
use App\Models\MarketingCampaign;
use App\Models\UnlistedProduct;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Finds Coverage Gaps: a funnel that pairs a Vip Product linked to a campaign
 * with a Vip Product that is not linked to that campaign. The unlinked one
 * would be held in Needs Review when bought. Purely informational: nothing is
 * ever blocked, and non-Vip products are ignored.
 */
class CampaignCoverageService
{
    /**
     * Numeric Shopify product ids of a funnel's offer items and trigger products.
     *
     * @param  iterable<int, mixed>  $items  rows or models with a product_id
     * @param  array<string, mixed>|null  $trigger
     * @return array<int, int>
     */
    public function funnelProductIds(iterable $items, ?array $trigger = null): array
    {
        $ids = [];

        foreach ($items as $item) {
            $ids[] = $this->numericId(is_array($item) ? ($item['product_id'] ?? null) : ($item->product_id ?? null));
        }

        foreach ((array) ($trigger['products'] ?? []) as $product) {
            $ids[] = $this->numericId($product['id'] ?? null);
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * Coverage Gaps of a set of products (one funnel), per active campaign that
     * has at least one of them linked.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, array{campaign: MarketingCampaign, uncovered: Collection<int, UnlistedProduct>}> keyed by campaign id
     */
    public function gapsForProducts(array $productIds): array
    {
        $vip = $this->vipProducts($productIds);

        if ($vip->count() < 2) {
            return [];
        }

        $gaps = [];

        CampaignProduct::query()
            ->whereIn('shopify_product_id', $vip->keys())
            ->whereHas('marketingCampaign', fn ($q) => $q->active())
            ->with('marketingCampaign')
            ->get()
            ->groupBy('marketing_campaign_id')
            ->each(function (Collection $linked) use ($vip, &$gaps) {
                $uncovered = $vip->except($linked->pluck('shopify_product_id')->all());

                if ($uncovered->isNotEmpty()) {
                    $campaign = $linked->first()->marketingCampaign;
                    $gaps[$campaign->id] = ['campaign' => $campaign, 'uncovered' => $uncovered->values()];
                }
            });

        return $gaps;
    }

    /**
     * Plain-language warnings for a funnel's products (empty when covered).
     *
     * @param  array<int, int>  $productIds
     * @return array<int, string>
     */
    public function warningsForProducts(array $productIds): array
    {
        return collect($this->gapsForProducts($productIds))
            ->map(fn (array $gap) => 'Coverage gap: this funnel pairs products linked to campaign "'.$gap['campaign']->name.'" with Vip products that are not linked to it ('
                .$gap['uncovered']->pluck('title')->implode(', ')
                .'). Customers who buy them from this campaign\'s email will have those readings held in Needs Review. Link them to the campaign to cover them.')
            ->values()
            ->all();
    }

    /**
     * Per-campaign report: every funnel containing one of the campaign's
     * products, with the Vip Products it leaves uncovered.
     *
     * @return array{funnels: array<int, array{funnel: Funnel, uncovered: Collection<int, UnlistedProduct>}>, uncovered: Collection<int, UnlistedProduct>}
     */
    public function reportForCampaign(MarketingCampaign $campaign): array
    {
        $linkedIds = $campaign->campaignProducts()->pluck('shopify_product_id')->map(fn ($id) => (int) $id);

        if ($linkedIds->isEmpty()) {
            return ['funnels' => [], 'uncovered' => collect()];
        }

        $rawIds = $linkedIds->flatMap(fn (int $id) => [(string) $id, 'gid://shopify/Product/'.$id])->all();

        $funnels = Funnel::query()
            ->whereHas('items', fn ($q) => $q->whereIn('product_id', $rawIds))
            ->with('items')
            ->orderBy('name')
            ->get();

        $rows = [];
        $all = collect();

        foreach ($funnels as $funnel) {
            $vip = $this->vipProducts($this->funnelProductIds($funnel->items, $funnel->trigger));
            $uncovered = $vip->except($linkedIds->all());

            if ($uncovered->isNotEmpty()) {
                $rows[] = ['funnel' => $funnel, 'uncovered' => $uncovered->values()];
                $all = $all->merge($uncovered);
            }
        }

        return ['funnels' => $rows, 'uncovered' => $all->unique('shopify_product_id')->values()];
    }

    /**
     * Warnings shown right after linking a product: funnels that pair it with
     * Vip Products the campaign does not cover.
     *
     * @return array<int, string>
     */
    public function warningsForLinkedProduct(MarketingCampaign $campaign, int $shopifyProductId): array
    {
        return collect($this->reportForCampaign($campaign)['funnels'])
            ->filter(fn (array $row) => in_array($shopifyProductId, $this->funnelProductIds($row['funnel']->items, $row['funnel']->trigger), true))
            ->map(fn (array $row) => 'Coverage gap: funnel "'.$row['funnel']->name.'" pairs this product with '
                .$row['uncovered']->pluck('title')->implode(', ')
                .', which are not linked to this campaign and would be held in Needs Review. Link them too to cover them.')
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int>  $productIds
     * @return Collection<int, UnlistedProduct> Vip products keyed by Shopify product id
     */
    private function vipProducts(array $productIds): Collection
    {
        if ($productIds === []) {
            return collect();
        }

        return UnlistedProduct::query()
            ->vip()
            ->whereIn('shopify_product_id', $productIds)
            ->get()
            ->keyBy('shopify_product_id');
    }

    private function numericId(mixed $id): int
    {
        return (int) Str::afterLast((string) $id, '/');
    }
}
