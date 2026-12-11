<?php

namespace App\Services\Funnels;

use App\Models\Funnels\SharedBundleDiscount;
use App\Services\Bundles\ShopifyAdminClient;
use App\Services\Bundles\ShopifyApiException;

/**
 * The shared automatic discounts of the bundle Function (ADR 0032): at most one per Combine Class. Every active
 * funnel of a class has its rules on its variants; this discount runs them, always on. A funnel's own start and end
 * dates are not checked by the Function (it has no UTC clock): the backend keeps a funnel's rules off its variants
 * outside its window (`funnels:sync-windows`).
 *
 * Callers hold the per-shop rule lock (FunnelSyncService::syncRules), so two syncs never create two discounts for
 * one class.
 */
class SharedDiscountService
{
    /** The discount's metafield that tells the Function which Combine Class it serves. */
    public const CLASS_KEY = 'class';

    public function __construct(protected ShopifyAdminClient $client) {}

    /**
     * The Shopify id of the class's shared discount: the stored one if it still exists (reactivated when it was
     * deactivated), otherwise a new one.
     *
     * @throws ShopifyApiException when the store has no free automatic discount slot, or Shopify refuses
     */
    public function ensure(int $combineClass): string
    {
        $shop = $this->client->credentials()->shopDomain();
        $row = SharedBundleDiscount::query()->where('shop_domain', $shop)->where('combine_class', $combineClass)->first();

        if ($row) {
            $state = $this->state($row->discount_id);
            if ($state === 'active') {
                return $row->discount_id;
            }
            if ($state === 'inactive') {
                $this->activate($row->discount_id);

                return $row->discount_id;
            }

            // Deleted in the Shopify admin: make a new one.
            $row->delete();
        }

        $this->assertFreeSlot();
        $id = $this->create($combineClass);
        SharedBundleDiscount::create(['shop_domain' => $shop, 'combine_class' => $combineClass, 'discount_id' => $id]);

        return $id;
    }

    /**
     * The title the merchant sees in the Discounts list.
     */
    public static function title(int $combineClass): string
    {
        $combines = match ($combineClass) {
            0 => 'product discounts only',
            1 => 'order discounts',
            2 => 'shipping discounts',
            default => 'order and shipping discounts',
        };

        return 'Scott bundle discounts: combines with '.$combines;
    }

    /**
     * 'active', 'inactive' (expired or scheduled), or null when the discount no longer exists in Shopify.
     */
    protected function state(string $discountId): ?string
    {
        $node = $this->client->query(<<<'GQL'
            query($id: ID!) {
                discountNode(id: $id) { id discount { ... on DiscountAutomaticApp { status } } }
            }
        GQL, ['id' => $discountId])['discountNode'] ?? null;

        $status = $node['discount']['status'] ?? null;

        return $status === null ? null : ($status === 'ACTIVE' ? 'active' : 'inactive');
    }

    protected function activate(string $discountId): void
    {
        $this->client->mutate('discountAutomaticActivate', <<<'GQL'
            mutation($id: ID!) {
                discountAutomaticActivate(id: $id) { automaticDiscountNode { id } userErrors { field message } }
            }
        GQL, ['id' => $discountId]);
    }

    /**
     * Shopify allows a fixed number of active automatic discounts per store, shared with the merchant's own and other
     * apps. Check before creating, so the merchant gets a clear message instead of Shopify's.
     */
    protected function assertFreeSlot(): void
    {
        $limit = (int) config('bundles.automatic_discount_limit', 25);
        $count = $this->activeAutomaticCount();

        if ($count >= $limit) {
            throw new ShopifyApiException($this->noSlotMessage($count));
        }
    }

    /**
     * How many active automatic discounts the store has now (all apps and the merchant together).
     */
    public function activeAutomaticCount(): int
    {
        return (int) ($this->client->query(<<<'GQL'
            query($query: String!) {
                discountNodesCount(query: $query) { count }
            }
        GQL, ['query' => 'status:active AND method:automatic'])['discountNodesCount']['count'] ?? 0);
    }

    protected function create(int $combineClass): string
    {
        $input = [
            'title' => self::title($combineClass),
            'functionHandle' => config('bundles.discount_function_handle', 'bundle-discount'),
            'discountClasses' => ['PRODUCT'],
            'startsAt' => now()->toIso8601String(),
            'endsAt' => null,
            'combinesWith' => [
                'productDiscounts' => true,
                'orderDiscounts' => (bool) ($combineClass & 1),
                'shippingDiscounts' => (bool) ($combineClass & 2),
            ],
            'metafields' => [[
                'namespace' => FunnelSyncService::CONFIG_NAMESPACE,
                'key' => self::CLASS_KEY,
                'type' => 'single_line_text_field',
                'value' => (string) $combineClass,
            ]],
        ];

        try {
            $payload = $this->client->mutate('discountAutomaticAppCreate', <<<'GQL'
                mutation($discount: DiscountAutomaticAppInput!) {
                    discountAutomaticAppCreate(automaticAppDiscount: $discount) {
                        automaticAppDiscount { discountId }
                        userErrors { field message code }
                    }
                }
            GQL, ['discount' => $input]);
        } catch (ShopifyApiException $e) {
            $lower = strtolower($e->getMessage());
            if (str_contains($lower, 'limit') || str_contains($lower, 'maximum')) {
                throw new ShopifyApiException($this->noSlotMessage(null));
            }
            if (str_contains($lower, 'function') || str_contains($lower, 'plus')) {
                throw new ShopifyApiException($e->getMessage().' The bundle discount runs as a Shopify Function: deploy the app (npm run deploy). On a live store, custom apps need Shopify Plus to run it.');
            }

            throw $e;
        }

        return $payload['automaticAppDiscount']['discountId'] ?? throw new ShopifyApiException('Shopify did not return the new discount.');
    }

    protected function noSlotMessage(?int $count): string
    {
        $limit = (int) config('bundles.automatic_discount_limit', 25);

        return sprintf(
            'Shopify allows %d active automatic discounts per store%s. The shared bundle discount needs one free slot: deactivate another automatic discount in Shopify, then sync again.',
            $limit,
            $count === null ? ' and the limit is reached' : " and this store has {$count}",
        );
    }
}
