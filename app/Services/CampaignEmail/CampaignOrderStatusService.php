<?php

declare(strict_types=1);

namespace App\Services\CampaignEmail;

use App\Contracts\Shopify\AdminApiClientInterface;
use App\Models\CampaignDelivery;
use RuntimeException;

/**
 * Live Shopify check run just before a campaign email is sent, so a reading is
 * never emailed for an order that was cancelled or refunded after the webhook
 * arrived (even if the refund webhook was missed or has not landed yet).
 *
 * A unit is blocked when the order is cancelled, when its line is gone, or when
 * the line's remaining quantity is below the unit number. Refunds consume the
 * extra units first, so unit 1 is only blocked once the whole line is refunded
 * (ADR 0032).
 */
class CampaignOrderStatusService
{
    public function __construct(
        private readonly AdminApiClientInterface $adminClient
    ) {}

    /**
     * The reason this delivery must not be emailed, or null when it may be.
     *
     * @throws RuntimeException when Shopify cannot be reached or the order cannot be read, so the caller retries instead of skipping the check
     */
    public function blockReason(CampaignDelivery $delivery): ?string
    {
        $response = $this->adminClient->query('admin/orders/get_order_send_status', [
            'id' => 'gid://shopify/Order/'.(int) $delivery->shopify_order_id,
        ]);

        $order = $response['data']['order'] ?? null;

        if (! is_array($order)) {
            throw new RuntimeException('Could not read order #'.$delivery->shopify_order_id.' from Shopify to check it before sending.');
        }

        if (! empty($order['cancelledAt'])) {
            return 'Order #'.$delivery->shopify_order_id.' was cancelled in Shopify before the email was sent.';
        }

        $lineGid = 'gid://shopify/LineItem/'.(int) $delivery->shopify_line_item_id;
        $remaining = null;

        foreach (($order['lineItems']['edges'] ?? []) as $edge) {
            if (($edge['node']['id'] ?? null) === $lineGid) {
                $remaining = (int) ($edge['node']['currentQuantity'] ?? 0);
                break;
            }
        }

        if ($remaining === null || $remaining < 1) {
            return 'The line item was refunded or removed in Shopify before the email was sent.';
        }

        if ($remaining < (int) $delivery->unit) {
            return 'This unit was refunded in Shopify before the email was sent.';
        }

        return null;
    }
}
