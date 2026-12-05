<?php

namespace Tests\Feature\Webhook\Campaign;

use App\Enums\NeedsReviewReason;
use App\Jobs\Campaign\SendCampaignEmailJob;
use App\Jobs\Campaign\SendCampaignReviewEntryDigestJob;
use App\Models\CampaignDelivery;
use App\Models\CampaignProduct;
use App\Models\CampaignProductResponse;
use App\Models\MarketingCampaign;
use App\Models\UnlistedProduct;
use App\Services\CampaignEmail\CampaignDeliveryLifecycle;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CampaignPaidWebhookControllerTest extends TestCase
{
    use RefreshDatabase;

    private function vip(int $productId): void
    {
        UnlistedProduct::updateOrCreate(
            ['shopify_product_id' => $productId],
            ['title' => 'Unlisted '.$productId, 'is_published' => true, 'is_vip' => true]
        );
    }

    private function activeCampaignWithResponse(string $campaignKey = 'spring-sale', int $productId = 111): CampaignProduct
    {
        $campaign = MarketingCampaign::create([
            'campaign_key' => $campaignKey,
            'name' => 'Spring Sale',
            'status' => MarketingCampaign::STATUS_ACTIVE,
        ]);

        $campaignProduct = CampaignProduct::create([
            'marketing_campaign_id' => $campaign->id,
            'shopify_product_id' => $productId,
            'shopify_variant_id' => 5001,
        ]);
        $this->vip($productId);

        CampaignProductResponse::create([
            'campaign_product_id' => $campaignProduct->id,
            'source' => CampaignProductResponse::SOURCE_AI,
            'body' => 'Generated marketing copy.',
            'generated_at' => now(),
        ]);

        return $campaignProduct;
    }

    private function orderPayload(array $lineItems, int $orderId = 9001, string $email = 'buyer@example.com'): array
    {
        return [
            'id' => $orderId,
            'email' => $email,
            'customer' => ['first_name' => 'Jane', 'last_name' => 'Doe'],
            'line_items' => $lineItems,
        ];
    }

    private function lineItem(int $productId, int $lineItemId, ?string $campaignKey, int $quantity = 1): array
    {
        $properties = [];
        if ($campaignKey !== null) {
            $properties[] = ['name' => '_campaign_key', 'value' => $campaignKey];
        }

        return [
            'id' => $lineItemId,
            'product_id' => $productId,
            'quantity' => $quantity,
            'properties' => $properties,
        ];
    }

    public function test_resolves_active_campaign_and_creates_pending_delivery(): void
    {
        Queue::fake([SendCampaignEmailJob::class, SendCampaignReviewEntryDigestJob::class]);
        $campaignProduct = $this->activeCampaignWithResponse();

        $response = $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 501, 'spring-sale'),
        ]));

        $response->assertOk();
        $this->assertDatabaseHas('campaign_deliveries', [
            'shopify_order_id' => 9001,
            'shopify_line_item_id' => 501,
            'campaign_product_id' => $campaignProduct->id,
            'status' => CampaignDelivery::STATUS_PENDING,
            'customer_email' => 'buyer@example.com',
        ]);

        $delivery = CampaignDelivery::where('shopify_line_item_id', 501)->firstOrFail();
        $this->assertNotNull($delivery->scheduled_at);

        // The webhook never queues a (delayed) send job: the delivery row is
        // the source of truth and the dispatcher claims it once due.
        Queue::assertNotPushed(SendCampaignEmailJob::class);
    }

    public function test_does_not_dispatch_send_job_for_failed_delivery(): void
    {
        Queue::fake([SendCampaignEmailJob::class, SendCampaignReviewEntryDigestJob::class]);
        $this->activeCampaignWithResponse();

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 510, null),
        ]));

        Queue::assertNotPushed(SendCampaignEmailJob::class);
    }

    private function assertHeld(int $lineItemId, NeedsReviewReason $reason, ?string $messageContains = null, int $unit = 1): CampaignDelivery
    {
        $delivery = CampaignDelivery::where('shopify_line_item_id', $lineItemId)->where('unit', $unit)->firstOrFail();

        $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $delivery->status);
        $this->assertSame($reason, $delivery->review_reason);
        $this->assertNotNull($delivery->needs_review_at);

        if ($messageContains !== null) {
            $this->assertStringContainsString($messageContains, (string) $delivery->review_message);
        }

        return $delivery;
    }

    public function test_missing_campaign_key_is_held_for_review_and_notifies_admin(): void
    {
        Queue::fake([SendCampaignEmailJob::class, SendCampaignReviewEntryDigestJob::class]);
        $this->activeCampaignWithResponse();

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 502, null),
        ]));

        $delivery = $this->assertHeld(502, NeedsReviewReason::CampaignKeyMissing, 'carries no campaign key');
        Queue::assertPushed(SendCampaignReviewEntryDigestJob::class, fn ($job) => $job->orderId === $delivery->shopify_order_id);
        Queue::assertNotPushed(SendCampaignEmailJob::class);
    }

    public function test_unknown_campaign_key_is_held_for_review(): void
    {
        $this->activeCampaignWithResponse();

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 503, 'does-not-exist'),
        ]));

        $this->assertHeld(503, NeedsReviewReason::CampaignKeyUnknown, '"does-not-exist"');
    }

    public function test_a_vip_product_not_linked_to_the_named_campaign_is_held_with_its_campaign_key(): void
    {
        $this->activeCampaignWithResponse('spring-sale', 111);
        $this->vip(222);

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(222, 540, 'spring-sale'),
        ]))->assertOk();

        $delivery = $this->assertHeld(540, NeedsReviewReason::ProductNotLinked, '"spring-sale"');
        $this->assertNull($delivery->campaign_product_id);
    }

    public function test_a_vip_line_with_no_campaign_link_at_all_and_no_key_is_held(): void
    {
        $this->vip(333);

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(333, 541, null),
        ]))->assertOk();

        $this->assertHeld(541, NeedsReviewReason::CampaignKeyMissing);
    }

    public function test_a_bundle_with_p1_linked_and_p2_unlinked_sends_p1_and_holds_p2(): void
    {
        $p1 = $this->activeCampaignWithResponse('spring-sale', 111);
        $this->vip(222);
        $this->vip(333);

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 542, 'spring-sale'),
            $this->lineItem(222, 543, 'spring-sale'),
            $this->lineItem(333, 544, 'spring-sale'),
        ]))->assertOk();

        $sent = CampaignDelivery::where('shopify_line_item_id', 542)->firstOrFail();
        $this->assertSame(CampaignDelivery::STATUS_PENDING, $sent->status);
        $this->assertSame($p1->id, $sent->campaign_product_id);

        $this->assertHeld(543, NeedsReviewReason::ProductNotLinked);
        $this->assertHeld(544, NeedsReviewReason::ProductNotLinked);
    }

    public function test_a_non_vip_line_in_the_same_order_creates_nothing(): void
    {
        $this->activeCampaignWithResponse('spring-sale', 111);

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 545, 'spring-sale'),
            $this->lineItem(999, 546, 'spring-sale'),
        ]))->assertOk();

        $this->assertDatabaseCount('campaign_deliveries', 1);
        $this->assertDatabaseMissing('campaign_deliveries', ['shopify_line_item_id' => 546]);
    }

    public function test_a_missing_email_holds_every_vip_line_with_the_pairing_kept(): void
    {
        $campaignProduct = $this->activeCampaignWithResponse('spring-sale', 111);
        $this->vip(222);

        $payload = $this->orderPayload([
            $this->lineItem(111, 547, 'spring-sale'),
            $this->lineItem(222, 548, 'spring-sale', 2),
            $this->lineItem(999, 549, 'spring-sale'),
        ]);
        unset($payload['email']);

        $this->postJson(route('webhook.shopify.campaign'), $payload)->assertOk();

        $first = $this->assertHeld(547, NeedsReviewReason::CustomerEmailMissing, 'no email on the order');
        $this->assertNull($first->customer_email);
        $this->assertSame($campaignProduct->id, $first->campaign_product_id);

        $this->assertHeld(548, NeedsReviewReason::CustomerEmailMissing, unit: 1);
        $this->assertHeld(548, NeedsReviewReason::CustomerEmailMissing, unit: 2);
        $this->assertDatabaseMissing('campaign_deliveries', ['shopify_line_item_id' => 549]);
    }

    public function test_a_missing_email_holds_only_unit_one_for_the_email_and_extra_units_stay_repeat_purchases(): void
    {
        $this->activeCampaignWithResponse('spring-sale', 111);

        $payload = $this->orderPayload([$this->lineItem(111, 560, 'spring-sale', 3)]);
        unset($payload['email']);

        $this->postJson(route('webhook.shopify.campaign'), $payload)->assertOk();

        $this->assertHeld(560, NeedsReviewReason::CustomerEmailMissing, unit: 1);
        $this->assertHeld(560, NeedsReviewReason::RepeatPurchase, 'unit 1', unit: 2);
        $this->assertHeld(560, NeedsReviewReason::RepeatPurchase, 'unit 1', unit: 3);
    }

    public function test_an_order_with_no_email_and_no_vip_lines_creates_nothing(): void
    {
        $payload = $this->orderPayload([$this->lineItem(999, 550, null)]);
        unset($payload['email']);

        $this->postJson(route('webhook.shopify.campaign'), $payload)->assertOk();

        $this->assertDatabaseCount('campaign_deliveries', 0);
    }

    public function test_a_campaign_paused_after_order_time_does_not_change_a_resolved_delivery(): void
    {
        $campaignProduct = $this->activeCampaignWithResponse();

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 551, 'spring-sale'),
        ]))->assertOk();

        $campaignProduct->marketingCampaign->update(['status' => MarketingCampaign::STATUS_DRAFT]);

        $this->assertSame(CampaignDelivery::STATUS_PENDING, CampaignDelivery::where('shopify_line_item_id', 551)->value('status'));
    }

    public function test_a_held_order_sends_one_digest_not_one_per_line_or_unit(): void
    {
        Queue::fake([SendCampaignEmailJob::class, SendCampaignReviewEntryDigestJob::class]);
        $this->activeCampaignWithResponse();

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 552, 'spring-sale', 4),
        ]))->assertOk();

        Queue::assertPushed(SendCampaignReviewEntryDigestJob::class, 1);
    }

    public function test_several_held_lines_and_units_in_one_order_send_a_single_digest(): void
    {
        Queue::fake([SendCampaignReviewEntryDigestJob::class]);
        $this->activeCampaignWithResponse('spring-sale', 111);
        $this->vip(222);
        $this->vip(333);

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 560, 'spring-sale', 3),
            $this->lineItem(222, 561, 'spring-sale'),
            $this->lineItem(333, 562, null, 2),
        ]))->assertOk();

        Queue::assertPushed(SendCampaignReviewEntryDigestJob::class, 1);
    }

    public function test_an_order_with_nothing_held_sends_no_digest(): void
    {
        Queue::fake([SendCampaignReviewEntryDigestJob::class]);
        $this->activeCampaignWithResponse();

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 563, 'spring-sale'),
        ]))->assertOk();

        Queue::assertNotPushed(SendCampaignReviewEntryDigestJob::class);
    }

    public function test_a_retried_webhook_does_not_send_a_second_digest(): void
    {
        Queue::fake([SendCampaignReviewEntryDigestJob::class]);
        $this->activeCampaignWithResponse();
        $payload = $this->orderPayload([$this->lineItem(111, 564, null, 2)]);

        $this->postJson(route('webhook.shopify.campaign'), $payload, ['X-Shopify-Webhook-Id' => 'wh-1'])->assertOk();
        $this->postJson(route('webhook.shopify.campaign'), $payload, ['X-Shopify-Webhook-Id' => 'wh-2'])->assertOk();

        Queue::assertPushed(SendCampaignReviewEntryDigestJob::class, 1);
    }

    public function test_inactive_campaign_is_held_for_review(): void
    {
        $campaign = MarketingCampaign::create([
            'campaign_key' => 'draft-campaign',
            'name' => 'Draft',
            'status' => MarketingCampaign::STATUS_DRAFT,
        ]);
        CampaignProduct::create([
            'marketing_campaign_id' => $campaign->id,
            'shopify_product_id' => 111,
            'shopify_variant_id' => 5001,
        ]);
        $this->vip(111);

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 504, 'draft-campaign'),
        ]));

        $this->assertHeld(504, NeedsReviewReason::CampaignInactive, '"draft-campaign"');
    }

    public function test_missing_response_is_held_for_review_with_the_pairing_kept(): void
    {
        $campaign = MarketingCampaign::create([
            'campaign_key' => 'no-response-yet',
            'name' => 'No Response',
            'status' => MarketingCampaign::STATUS_ACTIVE,
        ]);
        CampaignProduct::create([
            'marketing_campaign_id' => $campaign->id,
            'shopify_product_id' => 111,
            'shopify_variant_id' => 5001,
        ]);
        $this->vip(111);

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 505, 'no-response-yet'),
        ]));

        $delivery = $this->assertHeld(505, NeedsReviewReason::ResponseMissing, 'Response body not found');
        $this->assertNotNull($delivery->campaign_product_id);
    }

    public function test_duplicate_webhook_id_does_not_duplicate_deliveries(): void
    {
        $this->activeCampaignWithResponse();

        $payload = $this->orderPayload([$this->lineItem(111, 506, 'spring-sale')]);

        $headers = ['X-Shopify-Webhook-Id' => 'wh-dup-1'];

        $this->postJson(route('webhook.shopify.campaign'), $payload, $headers)->assertOk();
        $this->postJson(route('webhook.shopify.campaign'), $payload, $headers)->assertOk();

        $this->assertDatabaseCount('campaign_deliveries', 1);
    }

    public function test_schedule_is_computed_once_per_order_and_reused_across_line_items(): void
    {
        $productA = $this->activeCampaignWithResponse('spring-sale', 111);
        $campaignB = MarketingCampaign::create([
            'campaign_key' => 'summer-sale',
            'name' => 'Summer Sale',
            'status' => MarketingCampaign::STATUS_ACTIVE,
        ]);
        $productB = CampaignProduct::create([
            'marketing_campaign_id' => $campaignB->id,
            'shopify_product_id' => 222,
            'shopify_variant_id' => 5002,
        ]);
        $this->vip(222);
        CampaignProductResponse::create([
            'campaign_product_id' => $productB->id,
            'source' => CampaignProductResponse::SOURCE_AI,
            'body' => 'Summer copy.',
            'generated_at' => now(),
        ]);

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 507, 'spring-sale'),
            $this->lineItem(222, 508, 'summer-sale'),
        ]))->assertOk();

        $deliveries = CampaignDelivery::whereIn('shopify_line_item_id', [507, 508])->get();
        $this->assertCount(2, $deliveries);
        $this->assertTrue($deliveries[0]->scheduled_at->equalTo($deliveries[1]->scheduled_at));
    }

    public function test_quantity_one_creates_a_single_pending_unit(): void
    {
        $this->activeCampaignWithResponse();

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 520, 'spring-sale', 1),
        ]))->assertOk();

        $this->assertDatabaseCount('campaign_deliveries', 1);
        $this->assertDatabaseHas('campaign_deliveries', [
            'shopify_line_item_id' => 520,
            'unit' => 1,
            'status' => CampaignDelivery::STATUS_PENDING,
        ]);
    }

    public function test_quantity_three_sends_unit_one_and_holds_each_extra_unit_separately(): void
    {
        $this->activeCampaignWithResponse();

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 521, 'spring-sale', 3),
        ]))->assertOk();

        $units = CampaignDelivery::where('shopify_line_item_id', 521)->orderBy('unit')->get();
        $this->assertCount(3, $units);

        $this->assertSame(CampaignDelivery::STATUS_PENDING, $units[0]->status);
        $this->assertNull($units[0]->review_reason);

        foreach ([1, 2] as $extra) {
            $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $units[$extra]->status);
            $this->assertSame(NeedsReviewReason::RepeatPurchase, $units[$extra]->review_reason);
            $this->assertStringContainsString('order #9001', $units[$extra]->review_message);
            $this->assertStringContainsString('unit 1', $units[$extra]->review_message);
            $this->assertNotNull($units[$extra]->needs_review_at);
        }
    }

    public function test_a_later_order_for_the_same_pairing_and_email_is_held(): void
    {
        $this->activeCampaignWithResponse();

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([$this->lineItem(111, 522, 'spring-sale')], 9001))->assertOk();
        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([$this->lineItem(111, 523, 'spring-sale')], 9002))->assertOk();

        $this->assertSame(CampaignDelivery::STATUS_PENDING, CampaignDelivery::where('shopify_line_item_id', 522)->value('status'));

        $second = CampaignDelivery::where('shopify_line_item_id', 523)->firstOrFail();
        $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $second->status);
        $this->assertStringContainsString('order #9001', $second->review_message);
    }

    public function test_a_second_line_in_the_same_order_for_the_same_pairing_is_held(): void
    {
        $this->activeCampaignWithResponse();

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 524, 'spring-sale'),
            $this->lineItem(111, 525, 'spring-sale'),
        ]))->assertOk();

        $this->assertSame(CampaignDelivery::STATUS_PENDING, CampaignDelivery::where('shopify_line_item_id', 524)->value('status'));
        $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, CampaignDelivery::where('shopify_line_item_id', 525)->value('status'));
    }

    public function test_the_repeat_check_ignores_email_case_and_a_different_customer(): void
    {
        $this->activeCampaignWithResponse();

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([$this->lineItem(111, 526, 'spring-sale')], 9001, 'Buyer@Example.com'))->assertOk();
        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([$this->lineItem(111, 527, 'spring-sale')], 9002, 'buyer@example.com'))->assertOk();
        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([$this->lineItem(111, 528, 'spring-sale')], 9003, 'other@example.com'))->assertOk();

        $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, CampaignDelivery::where('shopify_line_item_id', 527)->value('status'));
        $this->assertSame(CampaignDelivery::STATUS_PENDING, CampaignDelivery::where('shopify_line_item_id', 528)->value('status'));
    }

    public function test_a_cancelled_earlier_delivery_does_not_make_a_rebuy_a_repeat(): void
    {
        $this->activeCampaignWithResponse();

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([$this->lineItem(111, 529, 'spring-sale')], 9001))->assertOk();
        CampaignDelivery::where('shopify_line_item_id', 529)->update(['status' => CampaignDelivery::STATUS_CANCELLED]);

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([$this->lineItem(111, 530, 'spring-sale')], 9002))->assertOk();

        $this->assertSame(CampaignDelivery::STATUS_PENDING, CampaignDelivery::where('shopify_line_item_id', 530)->value('status'));
    }

    public function test_a_retried_webhook_never_duplicates_units(): void
    {
        $this->activeCampaignWithResponse();
        $payload = $this->orderPayload([$this->lineItem(111, 531, 'spring-sale', 3)]);

        $this->postJson(route('webhook.shopify.campaign'), $payload, ['X-Shopify-Webhook-Id' => 'wh-a'])->assertOk();
        $this->postJson(route('webhook.shopify.campaign'), $payload, ['X-Shopify-Webhook-Id' => 'wh-b'])->assertOk();

        $this->assertSame(3, CampaignDelivery::where('shopify_line_item_id', 531)->count());
        $this->assertSame(1, CampaignDelivery::where('shopify_line_item_id', 531)->where('status', CampaignDelivery::STATUS_PENDING)->count());
    }

    public function test_held_extra_units_are_never_picked_up_by_the_dispatcher(): void
    {
        Queue::fake([SendCampaignEmailJob::class]);
        $this->activeCampaignWithResponse();

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(111, 532, 'spring-sale', 3),
        ]))->assertOk();
        CampaignDelivery::query()->update(['scheduled_at' => now()->subHour()]);

        $this->assertSame(1, app(CampaignDeliveryLifecycle::class)->dispatchDue());
    }

    public function test_a_delivery_can_exist_without_an_email(): void
    {
        $delivery = CampaignDelivery::create([
            'shopify_order_id' => 9001,
            'shopify_line_item_id' => 533,
            'customer_email' => null,
            'status' => CampaignDelivery::STATUS_NEEDS_REVIEW,
        ]);

        $this->assertNull($delivery->fresh()->customer_email);
        $this->assertSame(1, $delivery->fresh()->unit);
    }

    public function test_the_same_line_item_and_unit_cannot_exist_twice(): void
    {
        CampaignDelivery::create(['shopify_order_id' => 1, 'shopify_line_item_id' => 534, 'unit' => 1, 'customer_email' => 'a@example.com']);
        CampaignDelivery::create(['shopify_order_id' => 1, 'shopify_line_item_id' => 534, 'unit' => 2, 'customer_email' => 'a@example.com']);

        $this->expectException(QueryException::class);
        CampaignDelivery::create(['shopify_order_id' => 1, 'shopify_line_item_id' => 534, 'unit' => 2, 'customer_email' => 'a@example.com']);
    }

    public function test_order_with_only_reading_product_creates_zero_campaign_deliveries(): void
    {
        $this->activeCampaignWithResponse('spring-sale', 111);

        $this->postJson(route('webhook.shopify.campaign'), $this->orderPayload([
            $this->lineItem(999, 509, null),
        ]))->assertOk();

        $this->assertDatabaseCount('campaign_deliveries', 0);
    }
}
