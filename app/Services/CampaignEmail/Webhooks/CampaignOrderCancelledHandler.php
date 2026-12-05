<?php

declare(strict_types=1);

namespace App\Services\CampaignEmail\Webhooks;

use App\Contracts\Shopify\ShopifyWebhookHandlerInterface;
use App\Models\CampaignDelivery;
use App\Models\CampaignProduct;
use App\Models\ShopifyWebhookEvent;
use App\Models\UnlistedProduct;
use App\Services\CampaignEmail\CampaignDeliveryLifecycle;
use App\Services\Shopify\Webhooks\WebhookOutcome;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Handles Shopify orders/cancelled and refunds/create events for Campaign
 * Email Automation.
 *
 * - orders/cancelled -> cancel ALL unsent campaign deliveries for the order.
 * - refunds/create   -> cancel only the deliveries whose line item was
 *                       refunded.
 *
 * Only unsent deliveries are cancelled: a delivery already `sending` can no
 * longer be stopped and a sent email cannot be unsent.
 */
class CampaignOrderCancelledHandler implements ShopifyWebhookHandlerInterface
{
    public function __construct(private readonly CampaignDeliveryLifecycle $lifecycle) {}

    public function handle(ShopifyWebhookEvent $event): WebhookOutcome
    {
        $payload = (array) $event->payload;
        $orderId = (int) $event->shopify_order_id;
        $isRefund = str_contains(strtolower((string) $event->topic), 'refund');

        if (! (bool) config('campaign_email.cancel.enabled', true)) {
            return WebhookOutcome::ignored('cancel_disabled');
        }

        if ($isRefund) {
            $refunded = $this->refundedQuantities($payload);

            if (empty($refunded)) {
                return WebhookOutcome::ignored('no_refunded_line_items');
            }

            $this->assertRefundedDeliveriesExist($payload, $orderId);

            $cancelled = $this->lifecycle->applyRefund($orderId, $refunded);
        } else {
            $cancelled = $this->lifecycle->cancelForOrder($orderId);

            if ($cancelled === 0) {
                $this->assertDeliveriesNotPending($payload, $orderId);
            }
        }

        Log::channel('shopify_webhooks')->info('Campaign deliveries cancelled', [
            'event_id' => $event->id,
            'order_id' => $orderId,
            'topic' => $event->topic,
            'cancelled' => $cancelled,
        ]);

        return WebhookOutcome::processed();
    }

    /**
     * A cancellation that arrives before orders/paid was processed would
     * otherwise be lost. Throw so the inbox retries until the deliveries exist.
     *
     * @param  array<string,mixed>  $payload
     */
    private function assertDeliveriesNotPending(array $payload, int $orderId): void
    {
        $order = $payload['order'] ?? $payload;

        $productIds = collect((array) ($order['line_items'] ?? []))
            ->pluck('product_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($productIds === [] || ! CampaignProduct::whereIn('shopify_product_id', $productIds)->exists()) {
            return;
        }

        if (! CampaignDelivery::where('shopify_order_id', $orderId)->exists()) {
            throw new RuntimeException("Order {$orderId} was cancelled before its orders/paid event was processed; retrying.");
        }
    }

    /**
     * A refund that arrives before orders/paid was processed would otherwise
     * be lost. When a refunded line is a Campaign Product but the order has no
     * deliveries yet, throw so the inbox retries until they exist.
     *
     * @param  array<string,mixed>  $payload
     */
    private function assertRefundedDeliveriesExist(array $payload, int $orderId): void
    {
        $refund = $payload['refund'] ?? $payload;

        $productIds = collect((array) ($refund['refund_line_items'] ?? []))
            ->map(fn ($line) => (int) ($line['line_item']['product_id'] ?? 0))
            ->filter()
            ->all();

        // Vip lines count even when unpaired: they are held in Needs Review when
        // the paid event is processed, and must see the refund then.
        $isCampaignLine = $productIds !== [] && (
            CampaignProduct::whereIn('shopify_product_id', $productIds)->exists()
            || UnlistedProduct::vip()->whereIn('shopify_product_id', $productIds)->exists()
        );

        if (! $isCampaignLine) {
            return;
        }

        if (! CampaignDelivery::where('shopify_order_id', $orderId)->exists()) {
            throw new RuntimeException("Order {$orderId} was refunded before its orders/paid event was processed; retrying.");
        }
    }

    /**
     * Units refunded per order line item in a refunds/create payload.
     *
     * @param  array<string,mixed>  $payload
     * @return array<int,int> line item id => quantity
     */
    private function refundedQuantities(array $payload): array
    {
        $refund = $payload['refund'] ?? $payload;
        $lines = $refund['refund_line_items'] ?? $payload['refund_line_items'] ?? [];
        $quantities = [];

        foreach ($lines as $line) {
            $lineItemId = (int) ($line['line_item_id'] ?? ($line['line_item']['id'] ?? 0));

            if ($lineItemId === 0) {
                continue;
            }

            $quantities[$lineItemId] = ($quantities[$lineItemId] ?? 0) + max(1, (int) ($line['quantity'] ?? 1));
        }

        return $quantities;
    }
}
