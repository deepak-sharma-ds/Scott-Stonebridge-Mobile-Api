<?php

namespace Tests\Feature\Jobs\Campaign;

use App\Contracts\Shopify\AdminApiClientInterface;
use App\Jobs\Campaign\MarkCampaignOrderFulfilledJob;
use App\Jobs\Campaign\SendCampaignEmailJob;
use App\Mail\CampaignEmailMail;
use App\Models\CampaignDelivery;
use App\Models\CampaignProduct;
use App\Models\CampaignProductResponse;
use App\Models\MarketingCampaign;
use App\Services\CampaignEmail\CampaignDeliveryLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class CampaignOrderCheckBeforeSendTest extends TestCase
{
    use RefreshDatabase;

    private function delivery(int $unit = 1, bool $alreadySent = false): CampaignDelivery
    {
        $campaign = MarketingCampaign::create([
            'campaign_key' => 'spring-sale',
            'name' => 'Spring Sale',
            'status' => MarketingCampaign::STATUS_ACTIVE,
        ]);

        $product = CampaignProduct::create([
            'marketing_campaign_id' => $campaign->id,
            'shopify_product_id' => 111,
            'shopify_variant_id' => 5001,
            'email_subject' => 'Your Spring Surprise',
        ]);

        CampaignProductResponse::create([
            'campaign_product_id' => $product->id,
            'source' => CampaignProductResponse::SOURCE_AI,
            'body' => 'Generated marketing copy.',
            'generated_at' => now(),
        ]);

        return CampaignDelivery::create([
            'shopify_order_id' => 9001,
            'shopify_line_item_id' => 501,
            'unit' => $unit,
            'campaign_product_id' => $product->id,
            'customer_email' => 'buyer@example.com',
            'customer_name' => 'Jane Doe',
            'status' => CampaignDelivery::STATUS_PENDING,
            'scheduled_at' => now(),
            'send_history' => $alreadySent ? [['at' => now()->toIso8601String()]] : null,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $order
     */
    private function shopifyReturns(?array $order, bool $throw = false): void
    {
        $this->mock(AdminApiClientInterface::class, function ($mock) use ($order, $throw) {
            $expectation = $mock->shouldReceive('query')->with('admin/orders/get_order_send_status', \Mockery::type('array'));

            if ($throw) {
                $expectation->andThrow(new RuntimeException('Shopify down'));

                return;
            }

            $expectation->andReturn(['data' => ['order' => $order]]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function order(int $remaining, ?string $cancelledAt = null): array
    {
        return [
            'id' => 'gid://shopify/Order/9001',
            'cancelledAt' => $cancelledAt,
            'displayFinancialStatus' => 'PAID',
            'lineItems' => ['edges' => [['node' => ['id' => 'gid://shopify/LineItem/501', 'currentQuantity' => $remaining]]]],
        ];
    }

    private function runJob(CampaignDelivery $delivery): void
    {
        $lifecycle = app(CampaignDeliveryLifecycle::class);
        $token = (string) $lifecycle->claim($delivery->id, [CampaignDelivery::STATUS_PENDING]);

        (new SendCampaignEmailJob($delivery->id, $token))->handle($lifecycle);
    }

    public function test_a_paid_order_is_emailed(): void
    {
        Mail::fake();
        Queue::fake();
        $this->shopifyReturns($this->order(1));
        $delivery = $this->delivery();

        $this->runJob($delivery);

        Mail::assertSent(CampaignEmailMail::class);
        $this->assertSame(CampaignDelivery::STATUS_SENT, $delivery->fresh()->status);
    }

    public function test_a_cancelled_order_is_cancelled_without_mail_or_fulfilment(): void
    {
        Mail::fake();
        Queue::fake();
        $this->shopifyReturns($this->order(1, '2026-12-01T10:00:00Z'));
        $delivery = $this->delivery();

        $this->runJob($delivery);

        Mail::assertNothingSent();
        Queue::assertNotPushed(MarkCampaignOrderFulfilledJob::class);

        $delivery->refresh();
        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $delivery->status);
        $this->assertStringContainsString('cancelled', (string) $delivery->error_message);
        $this->assertNull($delivery->claim_token);
    }

    public function test_a_fully_refunded_line_is_cancelled(): void
    {
        Mail::fake();
        Queue::fake();
        $this->shopifyReturns($this->order(0));
        $delivery = $this->delivery();

        $this->runJob($delivery);

        Mail::assertNothingSent();
        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $delivery->fresh()->status);
    }

    public function test_a_missing_line_is_cancelled(): void
    {
        Mail::fake();
        Queue::fake();
        $order = $this->order(1);
        $order['lineItems']['edges'] = [];
        $this->shopifyReturns($order);
        $delivery = $this->delivery();

        $this->runJob($delivery);

        Mail::assertNothingSent();
        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $delivery->fresh()->status);
    }

    public function test_an_extra_unit_is_cancelled_when_refunded_but_unit_one_still_sends(): void
    {
        Mail::fake();
        Queue::fake();
        $this->shopifyReturns($this->order(1));

        $extra = $this->delivery(unit: 2);
        $this->runJob($extra);

        Mail::assertNothingSent();
        $this->assertSame(CampaignDelivery::STATUS_CANCELLED, $extra->fresh()->status);
        $this->assertStringContainsString('unit was refunded', (string) $extra->fresh()->error_message);
    }

    public function test_unit_one_sends_when_only_the_extra_units_were_refunded(): void
    {
        Mail::fake();
        Queue::fake();
        $this->shopifyReturns($this->order(1));
        $delivery = $this->delivery(unit: 1);

        $this->runJob($delivery);

        Mail::assertSent(CampaignEmailMail::class);
        $this->assertSame(CampaignDelivery::STATUS_SENT, $delivery->fresh()->status);
    }

    public function test_an_extra_unit_sends_when_enough_quantity_remains(): void
    {
        Mail::fake();
        Queue::fake();
        $this->shopifyReturns($this->order(2));
        $delivery = $this->delivery(unit: 2);

        $this->runJob($delivery);

        Mail::assertSent(CampaignEmailMail::class);
    }

    public function test_an_unreadable_order_throws_so_the_job_retries(): void
    {
        Mail::fake();
        $this->shopifyReturns(null);
        $delivery = $this->delivery();

        try {
            $this->runJob($delivery);
            $this->fail('Expected the job to throw.');
        } catch (RuntimeException) {
            // expected
        }

        Mail::assertNothingSent();
        $this->assertSame(CampaignDelivery::STATUS_SENDING, $delivery->fresh()->status);
    }

    public function test_a_shopify_failure_throws_so_the_job_retries(): void
    {
        Mail::fake();
        $this->shopifyReturns(null, throw: true);
        $delivery = $this->delivery();

        $this->expectException(RuntimeException::class);

        $this->runJob($delivery);
    }

    public function test_an_admin_resend_skips_the_order_check(): void
    {
        Mail::fake();
        Queue::fake();
        $this->mock(AdminApiClientInterface::class)->shouldNotReceive('query');
        $delivery = $this->delivery(alreadySent: true);

        $this->runJob($delivery);

        Mail::assertSent(CampaignEmailMail::class);
    }
}
