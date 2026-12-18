<?php

namespace App\Http\Requests\BundleOffers;

use App\Http\Requests\BaseApiRequest;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The bundle the shopper has chosen on the product page: a funnel and its variants with quantities.
 */
class BundleQuoteRequest extends BaseApiRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'funnel_id' => ['required', 'integer', 'min:1'],
            'lines' => ['required', 'array', 'min:1', 'max:'.(int) config('bundles.funnel.max_items', 100)],
            'lines.*.variant_id' => ['required', 'string', 'max:255', 'regex:/\d+\s*$/'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
        ];
    }
}
