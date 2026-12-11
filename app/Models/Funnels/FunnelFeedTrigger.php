<?php

namespace App\Models\Funnels;

use Database\Factories\Funnels\FunnelFeedTriggerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One indexed trigger of a published funnel: a product, a collection or a tag (ADR 0033).
 */
class FunnelFeedTrigger extends Model
{
    /** @use HasFactory<FunnelFeedTriggerFactory> */
    use HasFactory;

    public const PRODUCT = 'product';

    public const COLLECTION = 'collection';

    public const TAG = 'tag';

    public $timestamps = false;

    protected $fillable = ['funnel_id', 'kind', 'value'];

    public function funnel(): BelongsTo
    {
        return $this->belongsTo(Funnel::class);
    }

    /**
     * The stored value of a tag: the hash of its lower-cased text (tags are compared case-insensitively).
     */
    public static function tagValue(string $tag): string
    {
        return md5(mb_strtolower($tag));
    }
}
