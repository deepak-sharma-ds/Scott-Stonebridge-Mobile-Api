<?php

namespace Tests\Feature\Services\CampaignEmail;

use App\Enums\NeedsReviewReason;
use App\Jobs\Campaign\SendCampaignReviewEntryDigestJob;
use App\Mail\CampaignReviewDigestMail;
use App\Models\CampaignDelivery;
use App\Models\User;
use App\Services\CampaignEmail\CampaignReviewDigestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CampaignReviewDigestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'campaign_email.admin_notify_email' => 'admin@example.com',
            'campaign_email.review.reminder_hours' => [24, 72, 168],
            'campaign_email.review.recurring_hours' => 168,
        ]);
    }

    private function service(): CampaignReviewDigestService
    {
        return app(CampaignReviewDigestService::class);
    }

    private function held(Carbon $since, array $overrides = []): CampaignDelivery
    {
        static $lineItem = 9000;

        return CampaignDelivery::create(array_merge([
            'shopify_order_id' => 9001,
            'shopify_line_item_id' => $lineItem++,
            'customer_email' => 'buyer@example.com',
            'status' => CampaignDelivery::STATUS_NEEDS_REVIEW,
            'review_reason' => NeedsReviewReason::CampaignKeyMissing,
            'review_message' => NeedsReviewReason::CampaignKeyMissing->message(),
            'needs_review_at' => $since,
        ], $overrides));
    }

    public function test_the_entry_digest_is_one_email_per_order_listing_every_held_unit(): void
    {
        Mail::fake();
        $this->held(now(), ['shopify_line_item_id' => 1, 'unit' => 1]);
        $this->held(now(), ['shopify_line_item_id' => 1, 'unit' => 2]);
        $this->held(now(), ['shopify_line_item_id' => 2]);
        $this->held(now(), ['shopify_order_id' => 9002, 'shopify_line_item_id' => 3]);

        $this->assertTrue($this->service()->sendEntryDigest(9001));

        Mail::assertSent(CampaignReviewDigestMail::class, 1);
        Mail::assertSent(CampaignReviewDigestMail::class, function (CampaignReviewDigestMail $mail) {
            return $mail->hasTo('admin@example.com') && $mail->deliveries->count() === 3
                && $mail->deliveries->every(fn ($d) => $d->shopify_order_id === 9001);
        });
    }

    public function test_the_entry_digest_job_sends_the_digest(): void
    {
        Mail::fake();
        $this->held(now());

        (new SendCampaignReviewEntryDigestJob(9001))->handle($this->service());

        Mail::assertSent(CampaignReviewDigestMail::class, 1);
    }

    public function test_the_entry_digest_skips_entries_already_released(): void
    {
        Mail::fake();
        $this->held(now(), ['status' => CampaignDelivery::STATUS_PENDING]);

        $this->assertFalse($this->service()->sendEntryDigest(9001));

        Mail::assertNothingSent();
    }

    public function test_nothing_is_sent_when_no_reminder_is_due_yet(): void
    {
        Mail::fake();
        $this->held(now()->subHours(23));

        $this->assertSame(0, $this->service()->sendDueReminders());

        Mail::assertNothingSent();
    }

    public function test_the_first_reminder_goes_out_after_the_first_interval_and_is_counted(): void
    {
        Mail::fake();
        $delivery = $this->held(now()->subHours(25));

        $this->assertSame(1, $this->service()->sendDueReminders());

        Mail::assertSent(CampaignReviewDigestMail::class, fn ($mail) => str_contains($mail->label, 'Reminder 1 of 3'));
        $delivery->refresh();
        $this->assertSame(1, $delivery->review_reminders_sent);
        $this->assertNotNull($delivery->last_review_reminder_at);
        $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $delivery->status);
    }

    public function test_the_same_reminder_is_not_sent_twice(): void
    {
        Mail::fake();
        $this->held(now()->subHours(25));

        $this->service()->sendDueReminders();
        $this->assertSame(0, $this->service()->sendDueReminders());

        Mail::assertSent(CampaignReviewDigestMail::class, 1);
    }

    public function test_reminders_two_and_three_follow_their_own_intervals(): void
    {
        Mail::fake();
        $delivery = $this->held(now()->subHours(73), ['review_reminders_sent' => 1]);

        $this->assertSame(1, $this->service()->sendDueReminders());
        Mail::assertSent(CampaignReviewDigestMail::class, fn ($mail) => str_contains($mail->label, 'Reminder 2 of 3'));

        $delivery->update(['needs_review_at' => now()->subHours(169)]);
        $this->assertSame(1, $this->service()->sendDueReminders());
        Mail::assertSent(CampaignReviewDigestMail::class, fn ($mail) => str_contains($mail->label, 'Reminder 3 of 3'));

        $this->assertSame(3, $delivery->fresh()->review_reminders_sent);
    }

    public function test_after_the_last_reminder_a_slower_digest_recurs_while_it_is_still_held(): void
    {
        Mail::fake();
        $delivery = $this->held(now()->subDays(30), [
            'review_reminders_sent' => 3,
            'last_review_reminder_at' => now()->subHours(100),
        ]);

        $this->assertSame(0, $this->service()->sendDueReminders(), 'recurring interval has not passed yet');

        $delivery->update(['last_review_reminder_at' => now()->subHours(169)]);
        $this->assertSame(1, $this->service()->sendDueReminders());

        Mail::assertSent(CampaignReviewDigestMail::class, fn ($mail) => $mail->label === 'Still waiting');
        $this->assertSame(4, $delivery->fresh()->review_reminders_sent);
        $this->assertSame(CampaignDelivery::STATUS_NEEDS_REVIEW, $delivery->fresh()->status);
    }

    public function test_a_digest_lists_everything_held_but_only_counts_the_due_entries(): void
    {
        Mail::fake();
        $due = $this->held(now()->subHours(30));
        $notDue = $this->held(now()->subHours(2));

        $this->service()->sendDueReminders();

        Mail::assertSent(CampaignReviewDigestMail::class, fn ($mail) => $mail->deliveries->count() === 2);
        $this->assertSame(1, $due->fresh()->review_reminders_sent);
        $this->assertSame(0, $notDue->fresh()->review_reminders_sent);
    }

    public function test_entries_released_or_cancelled_drop_out_and_nothing_is_sent_when_none_remain(): void
    {
        Mail::fake();
        $this->held(now()->subDays(2), ['status' => CampaignDelivery::STATUS_PENDING]);
        $this->held(now()->subDays(2), ['status' => CampaignDelivery::STATUS_CANCELLED]);

        $this->assertSame(0, $this->service()->sendDueReminders());

        Mail::assertNothingSent();
    }

    public function test_a_bulk_of_held_units_is_one_reminder_email(): void
    {
        Mail::fake();
        foreach (range(1, 9) as $unit) {
            $this->held(now()->subHours(25), ['shopify_line_item_id' => 77, 'unit' => $unit]);
        }

        $this->assertSame(1, $this->service()->sendDueReminders());

        Mail::assertSent(CampaignReviewDigestMail::class, 1);
        Mail::assertSent(CampaignReviewDigestMail::class, fn ($mail) => $mail->deliveries->count() === 9);
    }

    public function test_without_an_admin_address_nothing_is_sent_and_reminders_stay_due(): void
    {
        Mail::fake();
        config(['campaign_email.admin_notify_email' => '']);
        $delivery = $this->held(now()->subHours(25));

        $this->assertFalse($this->service()->isRecipientConfigured());
        $this->assertSame(0, $this->service()->sendDueReminders());
        $this->assertFalse($this->service()->sendEntryDigest(9001));

        Mail::assertNothingSent();
        $this->assertSame(0, $delivery->fresh()->review_reminders_sent);
    }

    public function test_the_command_sends_due_reminders(): void
    {
        Mail::fake();
        $this->held(now()->subHours(25));

        $this->artisan('campaign-emails:send-review-reminders')->assertSuccessful();

        Mail::assertSent(CampaignReviewDigestMail::class, 1);
    }

    public function test_the_digest_email_names_the_reason_the_next_step_and_links_to_the_admin(): void
    {
        $delivery = $this->held(now()->subHours(5));
        $mail = new CampaignReviewDigestMail(collect([$delivery]), 'Reminder 1 of 3');

        $html = $mail->render();

        $this->assertStringContainsString('Campaign not found: this purchase carries no campaign key.', $html);
        $this->assertStringContainsString('Next step:', $html);
        $this->assertStringContainsString(route('admin.campaign_deliveries.show', $delivery), $html);
        $this->assertStringContainsString('Reminder 1 of 3', $html);
    }

    public function test_the_admin_list_warns_when_held_entries_have_no_recipient(): void
    {
        config(['campaign_email.admin_notify_email' => '']);
        $this->held(now());

        $this->actingAs(User::factory()->create())
            ->get(route('admin.campaign_deliveries.index'))
            ->assertOk()
            ->assertSee('no admin email is configured');
    }

    public function test_the_admin_list_does_not_warn_when_configured_or_nothing_is_held(): void
    {
        $this->held(now());
        $this->actingAs(User::factory()->create())
            ->get(route('admin.campaign_deliveries.index'))
            ->assertDontSee('no admin email is configured');

        config(['campaign_email.admin_notify_email' => '']);
        CampaignDelivery::query()->delete();
        $this->actingAs(User::factory()->create())
            ->get(route('admin.campaign_deliveries.index'))
            ->assertDontSee('no admin email is configured');
    }

    public function test_the_list_shows_how_long_each_entry_has_been_held_and_filters_the_long_waiting(): void
    {
        $this->held(now()->subDays(3), ['customer_name' => 'Recent Buyer', 'review_reminders_sent' => 1]);
        $this->held(now()->subDays(20), ['customer_name' => 'Waiting Buyer', 'review_reminders_sent' => 3]);

        $admin = User::factory()->create();

        $this->actingAs($admin)->get(route('admin.campaign_deliveries.index'))
            ->assertOk()->assertSee('Held for 3 days')->assertSee('Held for 2 weeks');

        $this->actingAs($admin)->get(route('admin.campaign_deliveries.index', ['review' => 'past_reminders']))
            ->assertOk()->assertSee('Waiting Buyer')->assertDontSee('Recent Buyer');
    }
}
