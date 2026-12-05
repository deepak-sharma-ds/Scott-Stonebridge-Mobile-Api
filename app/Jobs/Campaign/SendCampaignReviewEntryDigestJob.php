<?php

namespace App\Jobs\Campaign;

use App\Services\CampaignEmail\CampaignReviewDigestService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends the entry digest for the deliveries of one order that were just held in
 * Needs Review: one email per order, however many units are held.
 */
class SendCampaignReviewEntryDigestJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public int $orderId) {}

    public function handle(CampaignReviewDigestService $digests): void
    {
        $digests->sendEntryDigest($this->orderId);
    }
}
