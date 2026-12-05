<?php

namespace Tests\Feature\Webhook\Campaign;

use App\Enums\NeedsReviewReason;
use App\Models\CampaignDelivery;
use App\Models\CampaignProduct;
use App\Models\MarketingCampaign;
use App\Models\ShopifyWebhookEvent;
use App\Models\UnlistedProduct;
use App\Models\User;
use App\Services\CampaignEmail\Webhooks\CampaignOrderCancelledHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class CampaignOrderCancelledWebhookControllerTest extends TestCase
{
    use RefreshDatabase;

    private ?CampaignProduct $campaignProduct = null;

    private function campaignProduct(): CampaignProduct
    {
        if ($this->campaignProduct) {
            return $this->campaignProduct;
        }

        $campaign = MarketingCampaign::create([
            'campaign_key' => 'spring-sale',
            'name' => 'Spring Sale',
            'status' => MarketingCampaign::STATUS_ACTIVE,
        ]);

        return $this->campaignProduct = CampaignProduct::create([
            'marketing_campaign_id' => $campaign->id,
            'shopify_product_id' => 111,
            'shopify_variant_id' => 5001,
        ]);
    }

    private function delivery(array $overrides = []): CampaignDelivery
    {
        return CampaignDelivery::create(array_merge([
            'shopify_order_id' => 9001,
            'shopify_line_item_id' => 501,
            'campaign_product_id' => $this->campaignProduct()->id,
            'customer_email' => 'buyer@example.com',
            'status' => CampaignDelivery::STATUS_PENDING,
            'scheduled_at' => now()->addDays(5),
        ], $overrides));
    }

    public function test_order_cancelled_cancels_all_unsent_deliveries(): void
    {
        $first = $this->delivery(['shopify_line_item_id' => 501]);
        $second = $this->delivery(['shopify_line_item_id' => 502]);

        $response = $this->postJson(
            route('webhook.shopify.campaign.cancelled'),
            ['order' => ['id' => 9001]],
            ['X-Shopify-Topic' => 'orders/cancelled']
        );

        $response->assertOk();
        $this->assertDatabaseHas('shopify_webhook_events', ['endpoint' => 'campaign.cancelled', 'status' => 'processed']);

        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $first->refresh()->status);
        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $second->refresh()->status);
    }

    public function test_order_cancelled_leaves_already_sent_delivery_untouched(): void
    {
        $sent = $this->delivery([
            'status' => CampaignDelivery::STATUS_SENT,
            'sent_at' => now()->subHour(),
        ]);

        $this->postJson(
            route('webhook.shopify.campaign.cancelled'),
            ['order' => ['id' => 9001]],
            ['X-Shopify-Topic' => 'orders/cancelled']
        )->assertOk();

        $this->assertSame(CampaignDelivery::STATUS_SENT, $sent->refresh()->status);
    }

    public function test_refund_cancels_only_refunded_line_item(): void
    {
        $refunded = $this->delivery(['shopify_line_item_id' => 501]);
        $untouched = $this->delivery(['shopify_line_item_id' => 502]);

        $response = $this->postJson(
            route('webhook.shopify.campaign.cancelled'),
            [
                'refund' => [
                    'order_id' => 9001,
                    'refund_line_items' => [
                        ['line_item_id' => 501],
                    ],
                ],
            ],
            ['X-Shopify-Topic' => 'refunds/create']
        );

        $response->assertOk();
        $this->assertDatabaseHas('shopify_webhook_events', ['endpoint' => 'campaign.cancelled', 'status' => 'processed']);

        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $refunded->refresh()->status);
        $this->assertSame(CampaignDelivery::STATUS_PENDING, $untouched->refresh()->status);
    }

    /**
     * @param  array<int,int>  $quantities  line item id => units refunded
     */
    private function refund(array $quantities, int $orderId = 9001): void
    {
        $lines = [];
        foreach ($quantities as $lineItemId => $quantity) {
            $lines[] = ['line_item_id' => $lineItemId, 'quantity' => $quantity];
        }

        $this->postJson(
            route('webhook.shopify.campaign.cancelled'),
            ['refund' => ['order_id' => $orderId, 'refund_line_items' => $lines]],
            ['X-Shopify-Topic' => 'refunds/create']
        )->assertOk();
    }

    /**
     * @return array<int,CampaignDelivery> units 1..3 of line 501, extras held
     */
    private function quantityThree(): array
    {
        $units = [1 => $this->delivery(['unit' => 1])];

        foreach ([2, 3] as $unit) {
            $units[$unit] = $this->delivery([
                'unit' => $unit,
                'status' => CampaignDelivery::STATUS_NEEDS_REVIEW,
                'review_reason' => NeedsReviewReason::RepeatPurchase,
            ]);
        }

        return $units;
    }

    public function test_one_unit_refunded_cancels_one_extra_and_keeps_the_other_held(): void
    {
        $units = $this->quantityThree();

        $this->refund([501 => 1]);

        $this->assertSame(CampaignDelivery::STATUS_PENDING, $units[1]->refresh()->status);
        $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $units[2]->refresh()->status);
        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $units[3]->refresh()->status);
    }

    public function test_two_units_refunded_cancel_both_extras_and_leave_the_first(): void
    {
        $units = $this->quantityThree();

        $this->refund([501 => 2]);

        $this->assertSame(CampaignDelivery::STATUS_PENDING, $units[1]->refresh()->status);
        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $units[2]->refresh()->status);
        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $units[3]->refresh()->status);
    }

    public function test_whole_line_refunded_cancels_the_first_delivery_too(): void
    {
        $units = $this->quantityThree();

        $this->refund([501 => 3]);

        foreach ($units as $unit) {
            $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $unit->refresh()->status);
        }
    }

    public function test_separate_refunds_accumulate_per_unit(): void
    {
        $units = $this->quantityThree();

        $this->refund([501 => 1]);
        $this->refund([501 => 1]);

        $this->assertSame(CampaignDelivery::STATUS_PENDING, $units[1]->refresh()->status);
        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $units[2]->refresh()->status);
        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $units[3]->refresh()->status);
    }

    public function test_the_first_unit_survives_when_a_higher_unit_was_already_sent(): void
    {
        $units = $this->quantityThree();
        $units[3]->forceFill(['status' => CampaignDelivery::STATUS_SENT, 'sent_at' => now()])->save();

        $this->refund([501 => 2]);

        // 3 ordered, 2 refunded: one unit remains, which is unit 1.
        $this->assertSame(CampaignDelivery::STATUS_PENDING, $units[1]->refresh()->status);
        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $units[2]->refresh()->status);
        $this->assertSame(CampaignDelivery::STATUS_SENT, $units[3]->refresh()->status);
    }

    public function test_a_sent_first_delivery_is_not_touched_by_an_extra_unit_refund(): void
    {
        $units = $this->quantityThree();
        $units[1]->forceFill(['status' => CampaignDelivery::STATUS_SENT, 'sent_at' => now()])->save();

        $this->refund([501 => 1]);

        $this->assertSame(CampaignDelivery::STATUS_SENT, $units[1]->refresh()->status);
    }

    public function test_remaining_held_entries_of_a_partly_refunded_line_show_the_marker(): void
    {
        $units = $this->quantityThree();

        $this->refund([501 => 1]);

        $held = $units[2]->refresh();
        $this->assertSame(1, $held->line_refunded_quantity);
        $this->assertTrue($held->isPartlyRefunded());
        $this->assertFalse($units[3]->refresh()->isPartlyRefunded());

        $this->actingAs(User::factory()->create())
            ->get(route('admin.campaign_deliveries.show', $held))
            ->assertOk()
            ->assertSee('Partly refunded');
    }

    public function test_a_refund_before_the_paid_webhook_is_retried_until_deliveries_exist(): void
    {
        $this->campaignProduct();
        $event = (new ShopifyWebhookEvent)->forceFill([
            'topic' => 'refunds/create',
            'shopify_order_id' => 9001,
            'payload' => ['refund' => [
                'order_id' => 9001,
                'refund_line_items' => [['line_item_id' => 501, 'quantity' => 1, 'line_item' => ['id' => 501, 'product_id' => 111]]],
            ]],
        ]);

        try {
            app(CampaignOrderCancelledHandler::class)->handle($event);
            $this->fail('Expected a retry exception.');
        } catch (RuntimeException) {
            // inbox retries
        }

        $delivery = $this->delivery();
        app(CampaignOrderCancelledHandler::class)->handle($event);

        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $delivery->refresh()->status);
    }

    public function test_a_refund_for_an_unpaired_vip_line_before_the_paid_webhook_is_also_retried(): void
    {
        UnlistedProduct::create(['shopify_product_id' => 222, 'title' => 'Unpaired', 'is_vip' => true]);
        $event = (new ShopifyWebhookEvent)->forceFill([
            'topic' => 'refunds/create',
            'shopify_order_id' => 9001,
            'payload' => ['refund' => [
                'order_id' => 9001,
                'refund_line_items' => [['line_item_id' => 601, 'quantity' => 1, 'line_item' => ['id' => 601, 'product_id' => 222]]],
            ]],
        ]);

        $this->expectException(RuntimeException::class);

        app(CampaignOrderCancelledHandler::class)->handle($event);
    }

    public function test_order_with_only_reading_deliveries_does_not_error_or_cancel_campaign(): void
    {
        $response = $this->postJson(
            route('webhook.shopify.campaign.cancelled'),
            ['order' => ['id' => 9002]],
            ['X-Shopify-Topic' => 'orders/cancelled']
        );

        $response->assertOk();
        $this->assertDatabaseHas('shopify_webhook_events', ['endpoint' => 'campaign.cancelled', 'status' => 'processed']);
    }
}
