<?php

namespace Tests\Feature\Admin;

use App\Enums\NeedsReviewReason;
use App\Jobs\Campaign\SendCampaignEmailJob;
use App\Models\CampaignDelivery;
use App\Models\CampaignProduct;
use App\Models\CampaignProductResponse;
use App\Models\MarketingCampaign;
use App\Models\User;
use App\Services\CampaignEmail\CampaignDeliveryLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CampaignDeliveryReviewActionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['name' => 'Alex Admin']);
    }

    private function campaignProduct(bool $withResponse = true): CampaignProduct
    {
        $campaign = MarketingCampaign::firstOrCreate(['campaign_key' => 'spring'], [
            'name' => 'Spring',
            'status' => MarketingCampaign::STATUS_ACTIVE,
        ]);
        $product = CampaignProduct::firstOrCreate(
            ['marketing_campaign_id' => $campaign->id, 'shopify_product_id' => 111],
            ['shopify_variant_id' => 5001]
        );

        if ($withResponse) {
            CampaignProductResponse::firstOrCreate(
                ['campaign_product_id' => $product->id],
                ['source' => CampaignProductResponse::SOURCE_MANUAL, 'body' => 'Copy.']
            );
        }

        return $product;
    }

    private function held(array $overrides = []): CampaignDelivery
    {
        static $lineItem = 8000;

        return CampaignDelivery::create(array_merge([
            'shopify_order_id' => 9001,
            'shopify_line_item_id' => $lineItem++,
            'campaign_product_id' => $this->campaignProduct()->id,
            'customer_email' => 'buyer@example.com',
            'status' => CampaignDelivery::STATUS_NEEDS_REVIEW,
            'review_reason' => NeedsReviewReason::RepeatPurchase,
            'review_message' => NeedsReviewReason::RepeatPurchase->message(),
            'needs_review_at' => now()->subDay(),
            'scheduled_at' => now()->subHour(),
        ], $overrides));
    }

    public function test_release_now_makes_it_pending_records_the_admin_and_the_dispatcher_sends_it(): void
    {
        Queue::fake();
        $delivery = $this->held();

        $this->actingAs($this->admin)
            ->post(route('admin.campaign_deliveries.release', $delivery))
            ->assertSessionHas('success');

        $delivery->refresh();
        $this->assertSame(CampaignDelivery::STATUS_PENDING, $delivery->status);
        $this->assertSame($this->admin->id, $delivery->released_by);
        $this->assertNotNull($delivery->released_at);
        $this->assertNull($delivery->review_reason);
        $this->assertNull($delivery->review_message);
        $this->assertNull($delivery->needs_review_at);
        $this->assertTrue($delivery->scheduled_at->lessThanOrEqualTo(now()));

        $this->assertSame(1, app(CampaignDeliveryLifecycle::class)->dispatchDue());
        Queue::assertPushed(SendCampaignEmailJob::class);
    }

    public function test_release_at_a_chosen_time_schedules_it_and_waits(): void
    {
        Queue::fake();
        $delivery = $this->held();
        $at = now()->addDays(2)->startOfMinute();

        $this->actingAs($this->admin)
            ->post(route('admin.campaign_deliveries.release', $delivery), ['release_at' => $at->format('Y-m-d H:i:s')])
            ->assertSessionHas('success');

        $delivery->refresh();
        $this->assertSame(CampaignDelivery::STATUS_PENDING, $delivery->status);
        $this->assertTrue($delivery->scheduled_at->equalTo($at));
        $this->assertSame(0, app(CampaignDeliveryLifecycle::class)->dispatchDue());
        Queue::assertNotPushed(SendCampaignEmailJob::class);
    }

    public function test_release_is_refused_without_a_customer_email(): void
    {
        $delivery = $this->held(['customer_email' => null]);

        $this->actingAs($this->admin)
            ->post(route('admin.campaign_deliveries.release', $delivery))
            ->assertSessionHas('error');

        $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $delivery->fresh()->status);
        $this->assertNull($delivery->fresh()->released_by);
    }

    public function test_release_is_refused_without_a_resolved_response(): void
    {
        $unpaired = $this->held(['campaign_product_id' => null]);
        $noResponse = CampaignProduct::create([
            'marketing_campaign_id' => $this->campaignProduct()->marketing_campaign_id,
            'shopify_product_id' => 222,
            'shopify_variant_id' => 5002,
        ]);
        $withoutBody = $this->held(['campaign_product_id' => $noResponse->id]);

        foreach ([$unpaired, $withoutBody] as $delivery) {
            $this->actingAs($this->admin)
                ->post(route('admin.campaign_deliveries.release', $delivery))
                ->assertSessionHas('error');

            $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $delivery->fresh()->status);
        }
    }

    public function test_only_a_needs_review_delivery_can_be_released(): void
    {
        $pending = $this->held(['status' => CampaignDelivery::STATUS_PENDING, 'review_reason' => null, 'review_message' => null, 'needs_review_at' => null]);

        $this->actingAs($this->admin)
            ->post(route('admin.campaign_deliveries.release', $pending))
            ->assertSessionHas('error');

        $this->assertNull($pending->fresh()->released_by);
    }

    public function test_re_pairing_and_adding_the_email_then_releasing_works(): void
    {
        Queue::fake();
        $delivery = $this->held(['campaign_product_id' => null, 'customer_email' => 'old@example.com']);
        $pairing = $this->campaignProduct();

        $this->actingAs($this->admin)->put(route('admin.campaign_deliveries.update', $delivery), [
            'customer_email' => 'fixed@example.com',
            'campaign_product_id' => $pairing->id,
            'scheduled_at' => $delivery->scheduled_at->format('Y-m-d H:i:s'),
        ])->assertSessionHasNoErrors();

        $delivery->refresh();
        $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $delivery->status);
        $this->assertSame('fixed@example.com', $delivery->customer_email);
        $this->assertSame($pairing->id, $delivery->campaign_product_id);

        $this->actingAs($this->admin)
            ->post(route('admin.campaign_deliveries.release', $delivery))
            ->assertSessionHas('success');

        $this->assertSame(CampaignDelivery::STATUS_PENDING, $delivery->fresh()->status);
    }

    public function test_cancel_ends_a_held_entry_and_records_the_admin(): void
    {
        $delivery = $this->held();

        $this->actingAs($this->admin)
            ->post(route('admin.campaign_deliveries.cancel', $delivery))
            ->assertSessionHas('success');

        $delivery->refresh();
        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $delivery->status);
        $this->assertSame($this->admin->id, $delivery->cancelled_by);
        $this->assertNotNull($delivery->cancelled_at);
        $this->assertNull($delivery->fulfilled_at);
    }

    public function test_bulk_release_releases_what_it_can_and_lists_what_it_skipped(): void
    {
        $ok1 = $this->held();
        $ok2 = $this->held();
        $noEmail = $this->held(['customer_email' => null]);
        $notHeld = $this->held(['status' => CampaignDelivery::STATUS_SENT]);

        $response = $this->actingAs($this->admin)->post(route('admin.campaign_deliveries.bulk_release'), [
            'ids' => [$ok1->id, $ok2->id, $noEmail->id, $notHeld->id],
        ]);

        $response->assertSessionHas('success', '2 deliveries released.');
        $skipped = session('bulk_skipped');
        $this->assertCount(2, $skipped);
        $this->assertStringContainsString("#{$noEmail->id}", implode(' ', $skipped));

        foreach ([$ok1, $ok2] as $delivery) {
            $delivery->refresh();
            $this->assertSame(CampaignDelivery::STATUS_PENDING, $delivery->status);
            $this->assertSame($this->admin->id, $delivery->released_by);
        }
        $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $noEmail->fresh()->status);
        $this->assertSame(CampaignDelivery::STATUS_SENT, $notHeld->fresh()->status);
    }

    public function test_bulk_release_can_schedule_for_a_chosen_time(): void
    {
        $delivery = $this->held();
        $at = now()->addDay()->startOfMinute();

        $this->actingAs($this->admin)->post(route('admin.campaign_deliveries.bulk_release'), [
            'ids' => [$delivery->id],
            'release_at' => $at->format('Y-m-d H:i:s'),
        ])->assertSessionHas('success');

        $this->assertTrue($delivery->fresh()->scheduled_at->equalTo($at));
    }

    public function test_bulk_cancel_records_the_admin_on_each_cancelled_delivery(): void
    {
        $a = $this->held();
        $b = $this->held();
        $sent = $this->held(['status' => CampaignDelivery::STATUS_SENT]);

        $this->actingAs($this->admin)->post(route('admin.campaign_deliveries.bulk_cancel'), [
            'ids' => [$a->id, $b->id, $sent->id],
        ])->assertSessionHas('success', '2 deliveries cancelled.');

        foreach ([$a, $b] as $delivery) {
            $delivery->refresh();
            $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $delivery->status);
            $this->assertSame($this->admin->id, $delivery->cancelled_by);
        }
        $this->assertSame(CampaignDelivery::STATUS_SENT, $sent->fresh()->status);
        $this->assertCount(1, session('bulk_skipped'));
    }

    public function test_bulk_actions_require_a_selection(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.campaign_deliveries.bulk_release'), ['ids' => []])
            ->assertSessionHasErrors('ids');

        $this->actingAs($this->admin)
            ->post(route('admin.campaign_deliveries.bulk_cancel'), [])
            ->assertSessionHasErrors('ids');
    }

    public function test_the_delivery_page_shows_who_released_and_who_cancelled(): void
    {
        $released = $this->held();
        $this->actingAs($this->admin)->post(route('admin.campaign_deliveries.release', $released));

        $cancelled = $this->held();
        $this->actingAs($this->admin)->post(route('admin.campaign_deliveries.cancel', $cancelled));

        $this->actingAs($this->admin)->get(route('admin.campaign_deliveries.show', $released))
            ->assertOk()->assertSee('Released by')->assertSee('Alex Admin');

        $this->actingAs($this->admin)->get(route('admin.campaign_deliveries.show', $cancelled))
            ->assertOk()->assertSee('Cancelled by')->assertSee('Alex Admin');
    }

    public function test_the_list_offers_release_cancel_and_bulk_controls_for_a_held_entry(): void
    {
        $this->held(['customer_name' => 'Held Buyer']);

        $this->actingAs($this->admin)->get(route('admin.campaign_deliveries.index'))
            ->assertOk()
            ->assertSee('Release selected')
            ->assertSee('Cancel selected')
            ->assertSee('name="ids[]"', false);
    }
}
