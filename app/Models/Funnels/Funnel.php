<?php

namespace App\Models\Funnels;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class Funnel extends Model
{
    use SoftDeletes;

    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    /** Variant Selection (settings.variant_selection): one line per product with a variant dropdown (ADR 0031). */
    public const VARIANTS_DROPDOWN = 'dropdown';

    /** Variant Selection: one line per variant, all required (the behaviour before the dropdown). */
    public const VARIANTS_SEPARATE = 'separate';

    protected $fillable = [
        'shop_domain', 'name', 'status', 'draft_step', 'trigger', 'placements', 'settings', 'design', 'translations',
        'published_at', 'discount_ids', 'synced_variant_ids', 'sync_status', 'last_sync_error', 'last_synced_at', 'needs_review', 'review_reason', 'bundle_id',
    ];

    protected $casts = [
        'trigger' => 'array',
        'placements' => 'array',
        'settings' => 'array',
        'design' => 'array',
        'translations' => 'array',
        'discount_ids' => 'array',
        'synced_variant_ids' => 'array',
        'needs_review' => 'boolean',
        'draft_step' => 'integer',
        'last_synced_at' => 'datetime',
        'published_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // First time live: from then on an inactive funnel is Paused, before that it is a Draft.
        static::saving(function (Funnel $funnel) {
            if ($funnel->status === self::ACTIVE && ! $funnel->published_at) {
                $funnel->published_at = now();
                $funnel->draft_step = null;
            }
        });
    }

    public function items()
    {
        return $this->hasMany(FunnelItem::class)->orderBy('position');
    }

    public function stats()
    {
        return $this->hasMany(FunnelStat::class);
    }

    public function orders()
    {
        return $this->hasMany(FunnelOrder::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    /**
     * Never been live: still a draft (ADR 0030). Once published it is active or paused, never a draft again.
     */
    public function isDraft(): bool
    {
        return $this->published_at === null;
    }

    /**
     * Live on the storefront right now (active and inside the schedule, if any).
     */
    public function isLive(?\DateTimeInterface $at = null): bool
    {
        if (! $this->isActive()) {
            return false;
        }

        $at = $at ? Carbon::instance($at) : now();
        $start = $this->settings['starts_at'] ?? null;
        $end = $this->settings['ends_at'] ?? null;

        return (! $start || $at->gte($start)) && (! $end || $at->lte($end));
    }

    /**
     * Pages this funnel shows on, for tables: ["Productpage", "Cartpage"].
     */
    public function pageLabels(): array
    {
        $labels = [];
        if ($this->placements['product_page']['enabled'] ?? false) {
            $labels[] = 'Productpage';
        }
        if ($this->placements['cart_page']['enabled'] ?? false) {
            $labels[] = 'Cartpage';
        }

        return $labels;
    }
}
