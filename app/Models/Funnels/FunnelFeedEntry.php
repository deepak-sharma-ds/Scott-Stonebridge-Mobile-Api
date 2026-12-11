<?php

namespace App\Models\Funnels;

use Database\Factories\Funnels\FunnelFeedEntryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A published funnel as the storefront widget reads it (ADR 0033).
 */
class FunnelFeedEntry extends Model
{
    /** @use HasFactory<FunnelFeedEntryFactory> */
    use HasFactory;

    protected $fillable = [
        'funnel_id', 'shop_domain', 'payload', 'live_from', 'live_until',
        'trigger_all', 'has_cart_value', 'product_page', 'cart_page',
    ];

    protected $attributes = [
        'trigger_all' => false,
        'has_cart_value' => false,
        'product_page' => false,
        'cart_page' => false,
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'live_from' => 'datetime',
            'live_until' => 'datetime',
            'trigger_all' => 'boolean',
            'has_cart_value' => 'boolean',
            'product_page' => 'boolean',
            'cart_page' => 'boolean',
        ];
    }

    public function funnel(): BelongsTo
    {
        return $this->belongsTo(Funnel::class);
    }

    public function triggers(): HasMany
    {
        return $this->hasMany(FunnelFeedTrigger::class, 'funnel_id', 'funnel_id');
    }
}
