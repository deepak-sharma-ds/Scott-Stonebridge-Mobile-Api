<?php

namespace Tests\Feature\Jobs\Campaign;

use App\Contracts\Shopify\AdminApiClientInterface;
use App\Enums\NeedsReviewReason;
use App\Jobs\Campaign\NotifyCampaignFailureJob;
use App\Jobs\Campaign\SyncCampaignOrderReviewTagJob;
use App\Models\CampaignDelivery;
use App\Models\CampaignProduct;
use App\Models\CampaignProductResponse;
use App\Models\MarketingCampaign;
use App\Services\CampaignEmail\CampaignDeliveryAdminService;
use App\Services\CampaignEmail\CampaignDeliveryLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class SyncCampaignOrderReviewTagJobTest extends TestCase
{
    use RefreshDatabase;

    private function delivery(int $lineItem, string $status = CampaignDelivery::STATUS_NEEDS_REVIEW, int $unit = 1): CampaignDelivery
    {
        $campaign = MarketingCampaign::firstOrCreate(['campaign_key' => 'spring'], ['name' => 'Spring', 'status' => MarketingCampaign::STATUS_ACTIVE]);
        $product = CampaignProduct::firstOrCreate(
            ['marketing_campaign_id' => $campaign->id, 'shopify_product_id' => 111],
            ['shopify_variant_id' => 5001]
        );
        CampaignProductResponse::firstOrCreate(
            ['campaign_product_id' => $product->id],
            ['source' => CampaignProductResponse::SOURCE_MANUAL, 'body' => 'Copy.']
        );

        return CampaignDelivery::create([
            'shopify_order_id' => 9001,
            'shopify_line_item_id' => $lineItem,
            'unit' => $unit,
            'campaign_product_id' => $product->id,
            'customer_email' => 'buyer@example.com',
            'status' => $status,
            'review_reason' => $status === CampaignDelivery::STATUS_NEEDS_REVIEW ? NeedsReviewReason::RepeatPurchase : null,
            'scheduled_at' => now(),
        ]);
    }

    private function runJob(AdminApiClientInterface $client): void
    {
        (new SyncCampaignOrderReviewTagJob(9001))->handle($client);
    }

    public function test_the_tag_is_added_while_a_delivery_is_held(): void
    {
        $this->delivery(501);

        $client = $this->mock(AdminApiClientInterface::class);
        $client->shouldReceive('query')
            ->once()
            ->with('admin/orders/add_order_tags', ['id' => 'gid://shopify/Order/9001', 'tags' => ['campaign-needs-review']])
            ->andReturn(['data' => ['tagsAdd' => ['userErrors' => []]]]);

        $this->runJob($client);
    }

    public function test_the_tag_is_removed_only_when_the_last_held_delivery_is_gone(): void
    {
        $first = $this->delivery(501);
        $second = $this->delivery(501, unit: 2);

        $client = $this->mock(AdminApiClientInterface::class);
        $client->shouldReceive('query')->once()->with('admin/orders/add_order_tags', \Mockery::type('array'))
            ->andReturn(['data' => ['tagsAdd' => ['userErrors' => []]]]);
        $client->shouldReceive('query')->once()->with('admin/orders/remove_order_tags', ['id' => 'gid://shopify/Order/9001', 'tags' => ['campaign-needs-review']])
            ->andReturn(['data' => ['tagsRemove' => ['userErrors' => []]]]);

        $first->forceFill(['status' => CampaignDelivery::STATUS_CANCELLED])->save();
        $this->runJob($client); // one still held: tag stays

        $second->forceFill(['status' => CampaignDelivery::STATUS_PENDING])->save();
        $this->runJob($client); // none held: tag removed
    }

    public function test_a_shopify_failure_throws_so_the_job_retries_without_touching_delivery_state(): void
    {
        $delivery = $this->delivery(501);

        $client = $this->mock(AdminApiClientInterface::class);
        $client->shouldReceive('query')->andReturn(['data' => ['tagsAdd' => ['userErrors' => [['message' => 'nope']]]]]);

        try {
            $this->runJob($client);
            $this->fail('Expected the job to throw.');
        } catch (RuntimeException) {
            // retried by the queue
        }

        $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $delivery->fresh()->status);
    }

    public function test_the_final_failure_is_surfaced_to_the_admin(): void
    {
        Queue::fake();
        $delivery = $this->delivery(501);

        (new SyncCampaignOrderReviewTagJob(9001))->failed(new RuntimeException('Shopify down'));

        Queue::assertPushed(NotifyCampaignFailureJob::class, fn ($job) => $job->deliveryId === $delivery->id);
    }

    public function test_nothing_is_sent_to_shopify_when_the_tag_name_is_empty(): void
    {
        config(['campaign_email.review.order_tag' => '']);
        $this->delivery(501);

        $client = $this->mock(AdminApiClientInterface::class);
        $client->shouldNotReceive('query');

        $this->runJob($client);
    }

    public function test_lifecycle_transitions_queue_a_tag_sync(): void
    {
        Queue::fake();
        $lifecycle = app(CampaignDeliveryLifecycle::class);

        $pending = $this->delivery(501, CampaignDelivery::STATUS_PENDING);
        $lifecycle->holdForReview($pending, NeedsReviewReason::CampaignKeyMissing);
        Queue::assertPushed(SyncCampaignOrderReviewTagJob::class, 1);

        $lifecycle->release($pending->fresh());
        Queue::assertPushed(SyncCampaignOrderReviewTagJob::class, 2);

        $held = $this->delivery(502);
        $lifecycle->cancel($held);
        Queue::assertPushed(SyncCampaignOrderReviewTagJob::class, 3);

        $refunded = $this->delivery(503);
        $lifecycle->applyRefund(9001, [503 => 1]);
        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $refunded->fresh()->status);
        Queue::assertPushed(SyncCampaignOrderReviewTagJob::class, 4);
    }

    public function test_order_cancellation_and_deleting_a_held_delivery_queue_a_tag_sync(): void
    {
        Queue::fake();
        $lifecycle = app(CampaignDeliveryLifecycle::class);

        $this->delivery(601);
        $this->assertSame(1, $lifecycle->cancelForOrder(9001));
        Queue::assertPushed(SyncCampaignOrderReviewTagJob::class, 1);

        $held = $this->delivery(602);
        $this->assertTrue(app(CampaignDeliveryAdminService::class)->delete($held));
        Queue::assertPushed(SyncCampaignOrderReviewTagJob::class, 2);
    }

    public function test_no_customer_email_is_sent_for_the_held_state(): void
    {
        Mail::fake();
        Queue::fake();
        $lifecycle = app(CampaignDeliveryLifecycle::class);

        $lifecycle->holdForReview($this->delivery(501, CampaignDelivery::STATUS_PENDING), NeedsReviewReason::CampaignKeyMissing);

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }
}
