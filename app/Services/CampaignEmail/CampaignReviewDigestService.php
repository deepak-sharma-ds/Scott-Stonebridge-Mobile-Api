<?php

declare(strict_types=1);

namespace App\Services\CampaignEmail;

use App\Mail\CampaignReviewDigestMail;
use App\Models\CampaignDelivery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Admin digests for deliveries held in Needs Review.
 *
 * Entry digest: one email per order, sent when entries are created.
 * Reminders: the configured reminders, then a slower recurring digest, for as
 * long as anything is held. Each digest lists everything still held; entries
 * that were released or cancelled meanwhile drop out, and nothing is sent when
 * nothing is held. Sending never changes a delivery's state.
 */
class CampaignReviewDigestService
{
    /**
     * Send the entry digest for one order's held deliveries.
     *
     * @return bool whether an email was sent
     */
    public function sendEntryDigest(int $orderId): bool
    {
        $held = $this->heldQuery()->where('shopify_order_id', $orderId)->orderBy('id')->get();

        if ($held->isEmpty()) {
            return false;
        }

        return $this->send($held, 'New held deliveries — Order #'.$orderId);
    }

    /**
     * Send one digest of everything held if any delivery is due a reminder, and
     * record the reminder on the entries that were due.
     *
     * @return int number of digest emails sent (0 or 1)
     */
    public function sendDueReminders(?Carbon $now = null): int
    {
        $now ??= Carbon::now();

        $held = $this->heldQuery()->whereNotNull('needs_review_at')->orderBy('needs_review_at')->get();
        $due = $held->filter(fn (CampaignDelivery $delivery) => $this->isDue($delivery, $now));

        if ($due->isEmpty()) {
            return 0;
        }

        $stage = $due->max('review_reminders_sent');
        $total = count($this->reminderHours());
        $label = $stage < $total
            ? 'Reminder '.($stage + 1).' of '.$total
            : 'Still waiting';

        if (! $this->send($held, $label)) {
            return 0;
        }

        CampaignDelivery::query()
            ->whereIn('id', $due->pluck('id'))
            ->where('status', CampaignDelivery::STATUS_NEEDS_REVIEW)
            ->update([
                'review_reminders_sent' => DB::raw('review_reminders_sent + 1'),
                'last_review_reminder_at' => $now,
            ]);

        return 1;
    }

    /**
     * Whether the configured admin address is set; without it nothing is sent.
     */
    public function isRecipientConfigured(): bool
    {
        return (string) config('campaign_email.admin_notify_email') !== '';
    }

    private function isDue(CampaignDelivery $delivery, Carbon $now): bool
    {
        $hours = $this->reminderHours();
        $sent = (int) $delivery->review_reminders_sent;

        if ($sent < count($hours)) {
            return $delivery->needs_review_at->copy()->addHours($hours[$sent])->lessThanOrEqualTo($now);
        }

        $since = $delivery->last_review_reminder_at ?? $delivery->needs_review_at;

        return $since->copy()->addHours($this->recurringHours())->lessThanOrEqualTo($now);
    }

    /**
     * @return array<int,int>
     */
    private function reminderHours(): array
    {
        return array_values((array) config('campaign_email.review.reminder_hours', []));
    }

    private function recurringHours(): int
    {
        return max(1, (int) config('campaign_email.review.recurring_hours', 168));
    }

    private function heldQuery(): Builder
    {
        return CampaignDelivery::query()
            ->with('campaignProduct.marketingCampaign')
            ->where('status', CampaignDelivery::STATUS_NEEDS_REVIEW);
    }

    /**
     * @param  Collection<int,CampaignDelivery>  $deliveries
     */
    private function send(Collection $deliveries, string $label): bool
    {
        $admin = (string) config('campaign_email.admin_notify_email');

        if ($admin === '') {
            Log::channel('shopify_webhooks')->warning('Campaign admin notify email not configured; Needs Review digest not sent', [
                'held' => $deliveries->count(),
            ]);

            return false;
        }

        Mail::to($admin)->send(new CampaignReviewDigestMail($deliveries, $label));

        return true;
    }
}
