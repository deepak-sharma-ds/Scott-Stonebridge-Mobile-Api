<?php

namespace App\Jobs\Campaign;

use App\Contracts\Shopify\AdminApiClientInterface;
use App\Models\CampaignDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Keeps an internal tag on a Shopify order while any of its deliveries is in
 * Needs Review, and removes it when none remains. Reconciles from the current
 * database state, so it is idempotent and safe to retry or run twice.
 *
 * The tag is for the admin only: no customer note, status or email is written.
 * A failure never touches delivery state; it is retried, then surfaced to the
 * admin once.
 */
class SyncCampaignOrderReviewTagJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public function __construct(public int $orderId) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [30, 120, 300, 900];
    }

    public function handle(AdminApiClientInterface $adminClient): void
    {
        $tag = trim((string) config('campaign_email.review.order_tag'));

        if ($tag === '' || $this->orderId === 0) {
            return;
        }

        $held = CampaignDelivery::query()
            ->where('shopify_order_id', $this->orderId)
            ->where('status', CampaignDelivery::STATUS_NEEDS_REVIEW)
            ->exists();

        $operation = $held ? 'add_order_tags' : 'remove_order_tags';
        $field = $held ? 'tagsAdd' : 'tagsRemove';

        $response = $adminClient->query('admin/orders/'.$operation, [
            'id' => 'gid://shopify/Order/'.$this->orderId,
            'tags' => [$tag],
        ]);

        $errors = data_get($response, "data.{$field}.userErrors", []);

        if (! empty($errors) || ! empty($response['errors'] ?? null)) {
            throw new RuntimeException('Shopify refused the order tag change: '.json_encode($errors ?: $response['errors']));
        }
    }

    public function failed(Throwable $e): void
    {
        Log::channel('shopify_webhooks')->error('Campaign order review tag could not be synced', [
            'order_id' => $this->orderId,
            'error' => $e->getMessage(),
        ]);

        $deliveryId = CampaignDelivery::query()
            ->where('shopify_order_id', $this->orderId)
            ->orderByRaw('status = ? desc', [CampaignDelivery::STATUS_NEEDS_REVIEW])
            ->value('id');

        if ($deliveryId) {
            NotifyCampaignFailureJob::dispatch((int) $deliveryId, 'Could not update the internal Shopify order tag for order #'.$this->orderId.': '.$e->getMessage())
                ->onConnection(config('campaign_email.queue.connection'))
                ->onQueue(config('campaign_email.queue.mail'));
        }
    }
}
