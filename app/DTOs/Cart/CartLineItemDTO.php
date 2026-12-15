<?php

namespace App\DTOs\Cart;

use App\DTOs\Base\BaseDTO;
use InvalidArgumentException;

/**
 * Cart Line Item Data Transfer Object
 *
 * Represents a single line item in a Shopify cart with typed properties.
 * Each line item contains product variant information and quantity.
 *
 * Requirements: 16.2, 16.6, 16.7
 */
class CartLineItemDTO extends BaseDTO
{
    public function __construct(
        public readonly string $id,
        public readonly string $variantId,
        public readonly string $productId,
        public readonly string $title,
        public readonly int $quantity,
        public readonly array $price,
        public readonly ?array $compareAtPrice,
        public readonly ?string $image,
        public readonly array $attributes,
        public readonly bool $availableForSale,
        public readonly ?int $quantityAvailable,
        public readonly bool $currentlyNotInStock,
        public readonly ?array $selectedOptions,
        public readonly ?array $cost = null,
        public readonly array $discountAllocations = [],
    ) {
        $this->validate();
    }

    /**
     * Validate the cart line item data.
     *
     * @throws InvalidArgumentException
     */
    protected function validate(): void
    {
        $this->validateRequired($this->id, 'Line item ID');
        $this->validateRequired($this->variantId, 'Variant ID');
        $this->validateRequired($this->productId, 'Product ID');
        $this->validateRequired($this->title, 'Line item title');
        $this->validatePositive($this->quantity, 'Quantity');
    }

    /**
     * Create a CartLineItemDTO from Shopify API response data.
     *
     * Transforms raw Shopify GraphQL cart line item response into a typed DTO instance.
     * Handles nested merchandise and price information.
     *
     * @param  array  $data  Raw line item data from Shopify GraphQL response
     */
    public static function fromShopifyResponse(array $data): self
    {
        $merchandise = $data['merchandise'] ?? [];
        $product = $merchandise['product'] ?? [];

        return new self(
            id: $data['id'],
            variantId: $merchandise['id'] ?? '',
            productId: $product['id'] ?? '',
            title: $product['title'] ?? $merchandise['title'] ?? '',
            quantity: $data['quantity'] ?? 1,
            price: [
                'amount' => $merchandise['price']['amount'] ?? $data['price']['amount'] ?? '0.00',
                'currency' => $merchandise['price']['currencyCode'] ?? $data['price']['currencyCode'] ?? 'GBP',
            ],
            compareAtPrice: [
                'amount' => $merchandise['compareAtPrice']['amount'] ?? null,
                'currency' => $merchandise['compareAtPrice']['currencyCode'] ?? null,
            ],
            image: $merchandise['image']['url'] ?? $product['featuredImage']['url'] ?? null,
            attributes: $data['attributes'] ?? [],
            availableForSale: $merchandise['availableForSale'] ?? false,
            quantityAvailable: $merchandise['quantityAvailable'] ?? null,
            currentlyNotInStock: $merchandise['currentlyNotInStock'] ?? false,
            selectedOptions: $merchandise['selectedOptions'] ?? [],
            cost: self::cost($data['cost'] ?? null),
            discountAllocations: self::discountAllocations($data['discountAllocations'] ?? []),
        );
    }

    /**
     * The line's money as Shopify prices it now (automatic discounts included), or null when the query did not ask.
     *
     * @param  array<string, mixed>|null  $cost
     * @return array{total: string, subtotal: string, unit: string|null, compare_at_unit: string|null, currency: string}|null
     */
    protected static function cost(?array $cost): ?array
    {
        if (! $cost || ! isset($cost['totalAmount']['amount'])) {
            return null;
        }

        return [
            'total' => (string) $cost['totalAmount']['amount'],
            'subtotal' => (string) ($cost['subtotalAmount']['amount'] ?? $cost['totalAmount']['amount']),
            'unit' => isset($cost['amountPerQuantity']['amount']) ? (string) $cost['amountPerQuantity']['amount'] : null,
            'compare_at_unit' => isset($cost['compareAtAmountPerQuantity']['amount']) ? (string) $cost['compareAtAmountPerQuantity']['amount'] : null,
            'currency' => (string) ($cost['totalAmount']['currencyCode'] ?? ''),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $allocations
     * @return array<int, array{title: string|null, code: string|null, amount: string, currency: string}>
     */
    protected static function discountAllocations(array $allocations): array
    {
        return array_values(array_map(fn (array $a): array => [
            'title' => $a['title'] ?? null,
            'code' => $a['code'] ?? null,
            'amount' => (string) ($a['discountedAmount']['amount'] ?? '0.00'),
            'currency' => (string) ($a['discountedAmount']['currencyCode'] ?? ''),
        ], array_filter($allocations, 'is_array')));
    }
}
