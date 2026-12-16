<?php

namespace App\Models;

use App\Enums\NeedsReviewReason;
use App\Models\Concerns\HasTrackingToken;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CampaignDelivery extends Model
{
    use HasTrackingToken;

    public const STATUS_PENDING = 'pending';

    public const STATUS_GENERATED = 'generated';

    /** Claimed by exactly one send job; the email is being (or is about to be) sent. */
    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * Held for a human: the delivery cannot be resolved to exactly one active
     * Campaign Response. Never sent, fulfilled or retried automatically.
     */
    public const STATUS_NEEDS_REVIEW = 'needs_review';

    protected $fillable = [
        'shopify_order_id',
        'shopify_line_item_id',
        'unit',
        'line_refunded_quantity',
        'campaign_product_id',
        'customer_email',
        'customer_name',
        'status',
        'sent_at',
        'scheduled_at',
        'expedited_at',
        'fulfilled_at',
        'attempts',
        'error_message',
        'review_reason',
        'review_message',
        'needs_review_at',
        'review_reminders_sent',
        'last_review_reminder_at',
        'released_by',
        'released_at',
        'cancelled_by',
        'cancelled_at',
        'claim_token',
        'claimed_at',
        'release_count',
        'sent_manually',
        'fulfillment_error',
        'tracking_token',
        'message_id',
        'smtp_response',
        'send_history',
        'dispatched_at',
        'opened_at',
        'last_opened_at',
        'open_count',
        'opened_client_type',
        'opened_ip',
        'opened_user_agent',
    ];

    protected function casts(): array
    {
        return [
            'shopify_order_id' => 'integer',
            'shopify_line_item_id' => 'integer',
            'unit' => 'integer',
            'line_refunded_quantity' => 'integer',
            'attempts' => 'integer',
            'sent_at' => 'datetime',
            'scheduled_at' => 'datetime',
            'expedited_at' => 'datetime',
            'fulfilled_at' => 'datetime',
            'claimed_at' => 'datetime',
            'review_reason' => NeedsReviewReason::class,
            'needs_review_at' => 'datetime',
            'review_reminders_sent' => 'integer',
            'last_review_reminder_at' => 'datetime',
            'released_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'release_count' => 'integer',
            'sent_manually' => 'boolean',
            'send_history' => 'array',
            'dispatched_at' => 'datetime',
            'opened_at' => 'datetime',
            'last_opened_at' => 'datetime',
            'open_count' => 'integer',
        ];
    }

    public function campaignProduct(): BelongsTo
    {
        return $this->belongsTo(CampaignProduct::class);
    }

    /**
     * Atomically flag the delivery failed. Never overwrites a terminal
     * `sent`/`cancelled` state (e.g. a refund that landed mid-flight) and
     * releases any send claim. Returns whether the row was actually updated.
     */
    public function markFailed(string $message): bool
    {
        $attributes = [
            'status' => self::STATUS_FAILED,
            'error_message' => $message,
            'claim_token' => null,
            'claimed_at' => null,
        ];

        $updated = static::query()
            ->whereKey($this->getKey())
            ->whereNotIn('status', [self::STATUS_SENT, self::STATUS_CANCELLED])
            ->update($attributes);

        if ($updated === 1) {
            $this->forceFill($attributes)->syncOriginal();
        }

        return $updated === 1;
    }

    /** The admin who released this delivery from Needs Review. */
    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    /** The admin who cancelled this delivery. */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isNeedsReview(): bool
    {
        return $this->status === self::STATUS_NEEDS_REVIEW;
    }

    /** Some, but not all, units of this delivery's order line were refunded. */
    public function isPartlyRefunded(): bool
    {
        return $this->line_refunded_quantity > 0 && $this->status !== self::STATUS_CANCELLED;
    }

    /**
     * Deliveries that still depend on their Campaign Product pairing: not yet
     * sent, failed or cancelled.
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', [
            self::STATUS_PENDING,
            self::STATUS_GENERATED,
            self::STATUS_SENDING,
            self::STATUS_NEEDS_REVIEW,
        ]);
    }

    public function scopeNeedsReview(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_NEEDS_REVIEW);
    }

    /**
     * Needs Review entries that have been through every configured reminder
     * (the long-waiting ones).
     */
    public function scopeHeldPastReminders(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_NEEDS_REVIEW)
            ->where('review_reminders_sent', '>=', count((array) config('campaign_email.review.reminder_hours', [])));
    }

    /**
     * A sent delivery whose Shopify fulfilment is still outstanding.
     */
    public function needsFulfillment(): bool
    {
        return $this->status === self::STATUS_SENT && $this->fulfilled_at === null;
    }

    /**
     * Filter by delivery status when a non-empty status is given.
     */
    public function scopeStatus(Builder $query, ?string $status): Builder
    {
        if ($status === null || $status === '') {
            return $query;
        }

        return $query->where('status', $status);
    }

    /**
     * Match the term against customer email/name or the Shopify order id.
     */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($term) {
            $q->where('customer_email', 'like', "%{$term}%")
                ->orWhere('customer_name', 'like', "%{$term}%")
                ->orWhere('shopify_order_id', 'like', "%{$term}%");
        });
    }

    /**
     * Restrict to deliveries whose Campaign Product belongs to the given
     * Marketing Campaign.
     */
    public function scopeCampaign(Builder $query, ?int $marketingCampaignId): Builder
    {
        if (! $marketingCampaignId) {
            return $query;
        }

        return $query->whereHas(
            'campaignProduct',
            fn (Builder $q) => $q->where('marketing_campaign_id', $marketingCampaignId)
        );
    }

    /**
     * Human-readable status labels for the admin UI.
     *
     * @return array<string,string>
     */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_PENDING => 'Pending',
            self::STATUS_GENERATED => 'Generated',
            self::STATUS_SENDING => 'Sending',
            self::STATUS_SENT => 'Sent',
            self::STATUS_FAILED => 'Failed',
            self::STATUS_CANCELLED => 'Cancelled',
            self::STATUS_NEEDS_REVIEW => 'Needs Review',
        ];
    }
}
