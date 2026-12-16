<?php

namespace Tests\Feature\Services\CampaignEmail;

use App\Enums\NeedsReviewReason;
use App\Jobs\Campaign\SendCampaignEmailJob;
use App\Models\CampaignDelivery;
use App\Models\CampaignProduct;
use App\Models\CampaignProductResponse;
use App\Models\MarketingCampaign;
use App\Services\CampaignEmail\CampaignDeliveryLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class NeedsReviewTest extends TestCase
{
    use RefreshDatabase;

    private function lifecycle(): CampaignDeliveryLifecycle
    {
        return app(CampaignDeliveryLifecycle::class);
    }

    private function delivery(array $overrides = []): CampaignDelivery
    {
        static $lineItem = 7000;

        $campaign = MarketingCampaign::firstOrCreate(['campaign_key' => 'spring'], [
            'name' => 'Spring',
            'status' => MarketingCampaign::STATUS_ACTIVE,
        ]);
        $product = CampaignProduct::firstOrCreate(
            ['marketing_campaign_id' => $campaign->id, 'shopify_product_id' => 111],
            ['shopify_variant_id' => 5001]
        );
        CampaignProductResponse::firstOrCreate(
            ['campaign_product_id' => $product->id],
            ['source' => CampaignProductResponse::SOURCE_MANUAL, 'body' => 'Copy.']
        );

        return CampaignDelivery::create(array_merge([
            'shopify_order_id' => 9001,
            'shopify_line_item_id' => $lineItem++,
            'campaign_product_id' => $product->id,
            'customer_email' => 'buyer@example.com',
            'status' => CampaignDelivery::STATUS_PENDING,
            'scheduled_at' => now()->subMinute(),
        ], $overrides));
    }

    public function test_a_pending_delivery_can_be_held_with_each_reason(): void
    {
        foreach (NeedsReviewReason::cases() as $reason) {
            $delivery = $this->delivery();

            $this->assertTrue($this->lifecycle()->holdForReview($delivery, $reason, ['key' => 'spring', 'order' => 1, 'unit' => 2]));

            $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $delivery->status);
            $this->assertSame($reason, $delivery->review_reason);
            $this->assertSame($reason->message(['key' => 'spring', 'order' => 1, 'unit' => 2]), $delivery->review_message);
            $this->assertNotNull($delivery->needs_review_at);
        }
    }

    public function test_a_failed_delivery_can_be_moved_into_needs_review(): void
    {
        $delivery = $this->delivery(['status' => CampaignDelivery::STATUS_FAILED, 'error_message' => 'boom']);

        $this->assertTrue($this->lifecycle()->holdForReview($delivery, NeedsReviewReason::ResponseMissing));

        $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $delivery->status);
        $this->assertNull($delivery->error_message);
    }

    public function test_sending_sent_and_cancelled_deliveries_are_never_overwritten(): void
    {
        foreach ([CampaignDelivery::STATUS_SENDING, CampaignDelivery::STATUS_SENT, CampaignDelivery::STATUS_CANCELLED] as $status) {
            $delivery = $this->delivery(['status' => $status]);

            $this->assertFalse($this->lifecycle()->holdForReview($delivery, NeedsReviewReason::CampaignKeyMissing));
            $this->assertSame($status, $delivery->status);
            $this->assertNull($delivery->review_reason);
        }
    }

    public function test_holding_again_refreshes_the_reason_but_keeps_the_original_entry_time(): void
    {
        $delivery = $this->delivery();
        $this->lifecycle()->holdForReview($delivery, NeedsReviewReason::CampaignKeyMissing);
        $first = $delivery->needs_review_at;

        $this->travel(2)->hours();
        $this->assertTrue($this->lifecycle()->holdForReview($delivery, NeedsReviewReason::ResponseMissing));

        $this->assertSame(NeedsReviewReason::ResponseMissing, $delivery->review_reason);
        $this->assertTrue($first->equalTo($delivery->needs_review_at));
    }

    public function test_the_dispatcher_never_claims_a_needs_review_delivery(): void
    {
        Queue::fake();
        $delivery = $this->delivery();
        $this->lifecycle()->holdForReview($delivery, NeedsReviewReason::CampaignKeyMissing);

        $this->assertSame(0, $this->lifecycle()->dispatchDue());

        Queue::assertNotPushed(SendCampaignEmailJob::class);
        $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $delivery->fresh()->status);
    }

    public function test_overdue_and_stuck_recovery_ignore_needs_review(): void
    {
        $delivery = $this->delivery(['scheduled_at' => now()->subDay()]);
        $this->lifecycle()->holdForReview($delivery, NeedsReviewReason::CampaignKeyMissing);

        $this->assertSame(0, $this->lifecycle()->overdueCount());
        $this->assertSame(['finalized' => 0, 'released' => 0, 'failed' => 0], $this->lifecycle()->recoverStuck());
        $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $delivery->fresh()->status);
    }

    public function test_send_now_refuses_a_needs_review_delivery(): void
    {
        Queue::fake();
        $delivery = $this->delivery();
        $this->lifecycle()->holdForReview($delivery, NeedsReviewReason::CampaignKeyMissing);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Needs Review');

        try {
            $this->lifecycle()->sendNow($delivery);
        } finally {
            Queue::assertNotPushed(SendCampaignEmailJob::class);
            $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $delivery->fresh()->status);
        }
    }

    public function test_nothing_automatic_releases_needs_review(): void
    {
        $delivery = $this->delivery();
        $this->lifecycle()->holdForReview($delivery, NeedsReviewReason::CampaignKeyMissing);

        $this->lifecycle()->expediteOrder(9001, now());

        $delivery->refresh();
        $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $delivery->status);
        $this->assertNull($this->lifecycle()->reactivate($delivery));
    }

    public function test_a_cancelled_order_cancels_held_entries_too(): void
    {
        $delivery = $this->delivery();
        $this->lifecycle()->holdForReview($delivery, NeedsReviewReason::CampaignKeyMissing);

        $this->assertSame(1, $this->lifecycle()->cancelForOrder(9001));

        $delivery->refresh();
        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $delivery->status);
        $this->assertNotNull($delivery->cancelled_at);
    }

    public function test_failed_status_and_the_send_failure_path_are_unchanged(): void
    {
        $delivery = $this->delivery(['status' => CampaignDelivery::STATUS_SENDING, 'claim_token' => 'tok', 'claimed_at' => now()]);

        $this->assertTrue($this->lifecycle()->markSendFailed($delivery->id, 'tok', 'smtp down'));

        $delivery->refresh();
        $this->assertSame(CampaignDelivery::STATUS_FAILED, $delivery->status);
        $this->assertNull($delivery->review_reason);
    }
}
