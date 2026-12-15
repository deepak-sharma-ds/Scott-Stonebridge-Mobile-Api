<?php

declare(strict_types=1);

namespace App\Services\CampaignEmail\Webhooks;

use App\Contracts\Shopify\ShopifyWebhookHandlerInterface;
use App\Enums\NeedsReviewReason;
use App\Jobs\Campaign\SendCampaignReviewEntryDigestJob;
use App\Jobs\Campaign\SyncCampaignOrderReviewTagJob;
use App\Models\CampaignDelivery;
use App\Models\CampaignProduct;
use App\Models\EmailReadingProduct;
use App\Models\MarketingCampaign;
use App\Models\ShopifyWebhookEvent;
use App\Models\UnlistedProduct;
use App\Services\Shopify\ShippingScheduleResolver;
use App\Services\Shopify\Webhooks\WebhookOutcome;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Handles a Shopify orders/paid event for Campaign Email Automation.
 *
 * Fully isolated from the reading flow (separate endpoint, handler, tables).
 *
 * Every Vip line item (a product carrying the `vip` tag, or one registered
 * against any campaign) becomes one delivery per unit (ADR 0032). A unit that
 * resolves to exactly one active campaign + product + pre-generated response is
 * `pending` and sends on schedule. Any unit that cannot - for any of the nine
 * reasons in NeedsReviewReason - is held in Needs Review with the specific
 * reason, never guessed, never retried and never auto-fulfilled (ADR 0033).
 * Evidence is only the hidden `_campaign_key` line-item property (ADR 0002).
 * A campaign authorizes a purchase if it is active when the order arrives
 * (ADR 0034); later changes do not affect a resolved delivery.
 *
 * Lines that are not Vip products and not registered for any campaign belong to
 * other flows and create nothing here.
 */
class CampaignOrderPaidHandler implements ShopifyWebhookHandlerInterface
{
    public function __construct(private readonly ShippingScheduleResolver $scheduleResolver) {}

    public function handle(ShopifyWebhookEvent $event): WebhookOutcome
    {
        $payload = (array) $event->payload;
        $order = $payload['order'] ?? $payload;
        $orderId = (int) $event->shopify_order_id;

        $customerEmail = $order['email']
            ?? $order['contact_email']
            ?? ($order['customer']['email'] ?? null);
        $customerEmail = $customerEmail === null || trim((string) $customerEmail) === '' ? null : (string) $customerEmail;

        $allowlist = (array) config('campaign_email.test_emails', []);
        if (! empty($allowlist)) {
            $incoming = strtolower(trim((string) $customerEmail));

            if ($incoming === '' || ! in_array($incoming, $allowlist, true)) {
                return WebhookOutcome::ignored('not_in_test_allowlist');
            }
        }

        $lineItems = (array) ($order['line_items'] ?? []);

        $productIds = collect($lineItems)
            ->pluck('product_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        if (empty($productIds)) {
            return WebhookOutcome::ignored('no_line_items');
        }

        /** @var Collection<int,Collection<int,CampaignProduct>> $campaignProductsByProductId */
        $campaignProductsByProductId = CampaignProduct::whereIn('shopify_product_id', $productIds)
            ->get()
            ->groupBy('shopify_product_id');

        $vipIds = UnlistedProduct::whereIn('shopify_product_id', $productIds)
            ->where('is_vip', true)
            ->pluck('shopify_product_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $registeredIds = $campaignProductsByProductId->keys()->map(fn ($id) => (int) $id)->all();
        $candidateIds = array_values(array_unique(array_merge($registeredIds, $vipIds)));

        if (empty($candidateIds)) {
            return WebhookOutcome::ignored('no_matching_product');
        }

        $readingIds = EmailReadingProduct::active()
            ->automationEnabled()
            ->whereIn('shopify_product_id', $candidateIds)
            ->pluck('shopify_product_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $customerName = trim(
            (string) ($order['customer']['first_name'] ?? '').' '
            .(string) ($order['customer']['last_name'] ?? '')
        );
        if ($customerName === '') {
            $customerName = trim(
                (string) ($order['billing_address']['first_name'] ?? '').' '
                .(string) ($order['billing_address']['last_name'] ?? '')
            );
        }

        $sameDay = $this->scheduleResolver->hasSameDayUpgrade($order, 'campaign_email')
            && (bool) config('campaign_email.expedite.enabled', true);

        $existingScheduledAt = CampaignDelivery::where('shopify_order_id', $orderId)
            ->whereNotNull('scheduled_at')
            ->value('scheduled_at');

        $scheduledAt = $this->scheduleResolver->resolveScheduledAt(
            $existingScheduledAt ? Carbon::parse($existingScheduledAt) : null,
            $sameDay,
            'campaign_email'
        );
        $expeditedAt = ($sameDay && $scheduledAt) ? Carbon::now() : null;

        $created = 0;
        $held = 0;

        foreach ($lineItems as $line) {
            $productId = isset($line['product_id']) ? (int) $line['product_id'] : 0;
            $lineItemId = isset($line['id']) ? (int) $line['id'] : 0;

            if ($productId === 0 || $lineItemId === 0 || ! in_array($productId, $candidateIds, true)) {
                continue;
            }

            /** @var Collection<int,CampaignProduct> $candidates every CampaignProduct row for this product, across all campaigns */
            $candidates = $campaignProductsByProductId->get($productId, collect());

            [$campaignProduct, $reason, $context] = $this->classify(
                $line,
                $candidates,
                isVip: in_array($productId, $vipIds, true),
                isReadingProduct: in_array($productId, $readingIds, true),
                hasEmail: $customerEmail !== null,
            );

            $quantity = max(1, (int) ($line['quantity'] ?? 1));

            for ($unit = 1; $unit <= $quantity; $unit++) {
                if (CampaignDelivery::where('shopify_line_item_id', $lineItemId)->where('unit', $unit)->exists()) {
                    continue;
                }

                $unitReason = $reason;
                $unitContext = $context;

                // Only the first unit a customer ever gets for a pairing sends;
                // every further unit is a Repeat Purchase (ADR 0032).
                // A missing email only holds unit 1: further units of the same
                // line are still repeats, so they must not become sendable
                // just because the admin later adds the email.
                $emailMissing = $unitReason === NeedsReviewReason::CustomerEmailMissing;

                if (($unitReason === null || $emailMissing) && $campaignProduct !== null) {
                    $earlier = $emailMissing
                        ? ($unit > 1 ? $this->firstUnitOfLine($lineItemId) : null)
                        : $this->earlierDelivery((string) $customerEmail, $campaignProduct->id);

                    if ($earlier !== null) {
                        $unitReason = NeedsReviewReason::RepeatPurchase;
                        $unitContext = ['order' => $earlier->shopify_order_id, 'unit' => $earlier->unit];
                    }
                }

                $attributes = [
                    'shopify_order_id' => $orderId,
                    'campaign_product_id' => $campaignProduct?->id,
                    'customer_email' => $customerEmail,
                    'customer_name' => $customerName ?: null,
                    'scheduled_at' => $scheduledAt,
                    'expedited_at' => $expeditedAt,
                ];

                // The delivery row alone decides when it sends: the dispatcher
                // claims a pending one once scheduled_at is due (no delayed job).
                $attributes += $unitReason === null
                    ? ['status' => CampaignDelivery::STATUS_PENDING]
                    : [
                        'status' => CampaignDelivery::STATUS_NEEDS_REVIEW,
                        'review_reason' => $unitReason,
                        'review_message' => $unitReason->message($unitContext),
                        'needs_review_at' => Carbon::now(),
                    ];

                $delivery = CampaignDelivery::firstOrCreate(
                    ['shopify_line_item_id' => $lineItemId, 'unit' => $unit],
                    $attributes
                );

                if (! $delivery->wasRecentlyCreated) {
                    continue;
                }

                if ($unitReason === null) {
                    $created++;

                    continue;
                }

                $held++;
            }
        }

        // One digest per order, however many units are held.
        if ($held > 0) {
            SendCampaignReviewEntryDigestJob::dispatch($orderId)
                ->onConnection(config('campaign_email.queue.connection'))
                ->onQueue(config('campaign_email.queue.mail'));

            SyncCampaignOrderReviewTagJob::dispatch($orderId)
                ->onConnection(config('campaign_email.queue.connection'))
                ->onQueue(config('campaign_email.queue.mail'));
        }

        Log::channel('shopify_webhooks')->info('Campaign webhook processed', [
            'event_id' => $event->id,
            'order_id' => $orderId,
            'created' => $created,
            'held_for_review' => $held,
            'scheduled_at' => $scheduledAt?->toIso8601String(),
            'same_day' => $sameDay,
        ]);

        return WebhookOutcome::processed();
    }

    /**
     * Decide where a Vip line stands: the resolved pairing (when there is one)
     * and the Needs Review reason (null when the line can send).
     *
     * A missing customer email takes priority as the reason, but the pairing is
     * still resolved so the admin only has to add the email.
     *
     * @param  array<string,mixed>  $line
     * @param  Collection<int,CampaignProduct>  $candidates
     * @return array{0: ?CampaignProduct, 1: ?NeedsReviewReason, 2: array<string,mixed>}
     */
    private function classify(array $line, Collection $candidates, bool $isVip, bool $isReadingProduct, bool $hasEmail): array
    {
        if ($isReadingProduct) {
            [$campaignProduct, $reason, $context] = [null, NeedsReviewReason::AmbiguousProduct, []];
        } elseif (! $isVip) {
            [$campaignProduct, $reason, $context] = [null, NeedsReviewReason::NotVipProduct, []];
        } else {
            [$campaignProduct, $reason, $context] = $this->resolvePairing($line, $candidates);
        }

        if (! $hasEmail) {
            $reason = NeedsReviewReason::CustomerEmailMissing;
        }

        return [$campaignProduct, $reason, $context];
    }

    /**
     * The customer's earlier delivery for this Campaign Product, in any state
     * except cancelled (a refunded first purchase never delivered, so a re-buy
     * is legitimate). Customer means the same email, case-insensitively.
     */
    private function earlierDelivery(string $customerEmail, int $campaignProductId): ?CampaignDelivery
    {
        return CampaignDelivery::query()
            ->where('campaign_product_id', $campaignProductId)
            ->whereRaw('LOWER(customer_email) = ?', [strtolower(trim($customerEmail))])
            ->where('status', '!=', CampaignDelivery::STATUS_CANCELLED)
            ->orderBy('id')
            ->first();
    }

    /**
     * Unit 1 of an order line, the delivery every further unit repeats.
     */
    private function firstUnitOfLine(int $lineItemId): ?CampaignDelivery
    {
        return CampaignDelivery::query()
            ->where('shopify_line_item_id', $lineItemId)
            ->where('unit', 1)
            ->where('status', '!=', CampaignDelivery::STATUS_CANCELLED)
            ->first();
    }

    /**
     * Resolve a Vip line to its (campaign, product) pairing, or the specific
     * reason it cannot be resolved. Never guesses: a campaign-linked product
     * with no resolvable `_campaign_key` is held rather than given one of its
     * candidate campaigns.
     *
     * @param  array<string,mixed>  $line
     * @param  Collection<int,CampaignProduct>  $candidates  every CampaignProduct row for this Shopify product, across all campaigns
     * @return array{0: ?CampaignProduct, 1: ?NeedsReviewReason, 2: array<string,mixed>}
     */
    private function resolvePairing(array $line, Collection $candidates): array
    {
        $campaignKey = null;
        foreach ((array) ($line['properties'] ?? []) as $prop) {
            if ((string) ($prop['name'] ?? '') === '_campaign_key') {
                $campaignKey = trim((string) ($prop['value'] ?? ''));
                break;
            }
        }

        if (! $campaignKey) {
            return [null, NeedsReviewReason::CampaignKeyMissing, []];
        }

        $context = ['key' => $campaignKey];

        $campaign = MarketingCampaign::where('campaign_key', $campaignKey)->first();
        if (! $campaign) {
            return [null, NeedsReviewReason::CampaignKeyUnknown, $context];
        }

        if ($campaign->status !== MarketingCampaign::STATUS_ACTIVE) {
            return [null, NeedsReviewReason::CampaignInactive, $context];
        }

        $campaignProduct = $candidates->firstWhere('marketing_campaign_id', $campaign->id);
        if (! $campaignProduct) {
            return [null, NeedsReviewReason::ProductNotLinked, $context];
        }

        if (! $campaignProduct->response) {
            return [$campaignProduct, NeedsReviewReason::ResponseMissing, $context];
        }

        return [$campaignProduct, null, $context];
    }
}
