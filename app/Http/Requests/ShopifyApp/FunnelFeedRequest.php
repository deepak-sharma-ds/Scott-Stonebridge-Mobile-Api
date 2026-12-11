<?php

namespace App\Http\Requests\ShopifyApp;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/**
 * The Page Context the storefront widget sends to the feed (ADR 0033). Auth: the Shopify app proxy signature
 * (VerifyAppProxySignature). The body is JSON, also accepted as text/plain (what sendBeacon sends).
 */
class FunnelFeedRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $body = $this->getContent();

        if (strlen($body) > (int) config('bundles.feed.max_body_bytes', 65536)) {
            throw new HttpResponseException(response()->json(['message' => 'The request is too large.'], 413));
        }

        if (! $this->isJson()) {
            $decoded = json_decode($body, true);
            $this->merge(is_array($decoded) ? $decoded : []);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(['product', 'cart', 'guard'])],
            'product' => ['required_if:type,product', 'array'],
            'product.id' => ['required_with:product', 'integer'],
            'product.tags' => ['nullable', 'array', 'max:250'],
            'product.tags.*' => ['string', 'max:255'],
            'product.collections' => ['nullable', 'array', 'max:250'],
            'product.collections.*' => ['integer'],
            'cart' => ['required_if:type,cart', 'array'],
            'cart.total' => ['nullable', 'integer', 'min:0'],
            'cart.items' => ['present_with:cart', 'array', 'max:250'],
            'cart.items.*.id' => ['required', 'integer'],
            'cart.items.*.tags' => ['nullable', 'array', 'max:250'],
            'cart.items.*.tags.*' => ['string', 'max:255'],
            'cart.items.*.collections' => ['nullable', 'array', 'max:250'],
            'cart.items.*.collections.*' => ['integer'],
            'cart_funnels' => ['nullable', 'array', 'max:100'],
            'cart_funnels.*' => ['integer', 'min:1'],
        ];
    }
}
