<?php

namespace App\Models\Funnels;

use Illuminate\Database\Eloquent\Model;

/**
 * A shared automatic discount of the bundle Function: the one of a Combine Class in a shop (ADR 0032).
 */
class SharedBundleDiscount extends Model
{
    protected $fillable = ['shop_domain', 'combine_class', 'discount_id'];

    protected $casts = [
        'combine_class' => 'integer',
    ];
}
