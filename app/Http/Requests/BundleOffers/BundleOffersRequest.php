<?php

namespace App\Http\Requests\BundleOffers;

use App\Http\Requests\BaseApiRequest;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * What the mobile app tells the backend to get the bundle funnels of a screen: a product page (`product_id`) or the
 * cart (`cart_id`). The backend reads the product's tags and collections, and the cart's lines, from Shopify itself.
 */
class BundleOffersRequest extends BaseApiRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'in:product,cart'],
            'product_id' => ['required_if:type,product', 'nullable', 'string', 'max:255', 'regex:/\d+\s*$/'],
            'cart_id' => ['required_if:type,cart', 'nullable', 'string', 'max:255'],
        ];
    }
}
