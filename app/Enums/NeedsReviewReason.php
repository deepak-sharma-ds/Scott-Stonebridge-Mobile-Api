<?php

namespace App\Enums;

/**
 * Why a Campaign Delivery is held in Needs Review. One case per cause in the
 * spec's reason catalogue; each carries the admin-facing message and a plain
 * next step. Messages never reach customers.
 */
enum NeedsReviewReason: string
{
    case CampaignKeyMissing = 'campaign_key_missing';
    case CampaignKeyUnknown = 'campaign_key_unknown';
    case CampaignInactive = 'campaign_inactive';
    case ProductNotLinked = 'product_not_linked';
    case ResponseMissing = 'response_missing';
    case NotVipProduct = 'not_vip_product';
    case AmbiguousProduct = 'ambiguous_product';
    case RepeatPurchase = 'repeat_purchase';
    case CustomerEmailMissing = 'customer_email_missing';

    /**
     * The admin-facing message. Context keys: `key` (campaign key), `order`
     * (earlier order id) and `unit` (unit number of the repeat purchase).
     *
     * @param  array{key?: string|null, order?: int|string|null, unit?: int|string|null}  $context
     */
    public function message(array $context = []): string
    {
        $key = $this->contextValue($context, 'key', 'unknown');

        return match ($this) {
            self::CampaignKeyMissing => 'Campaign not found: this purchase carries no campaign key.',
            self::CampaignKeyUnknown => "Campaign not found: key \"{$key}\" matches no campaign.",
            self::CampaignInactive => "Campaign inactive: \"{$key}\" was not active at order time.",
            self::ProductNotLinked => "Product not linked: this Vip Product has no pairing with campaign \"{$key}\".",
            self::ResponseMissing => 'Response body not found: no response has been generated or written for this pairing.',
            self::NotVipProduct => "Not a Vip Product: the product isn't vip-tagged in the synced catalog.",
            self::AmbiguousProduct => 'Ambiguous product: it is registered in both the campaign and reading flows.',
            self::RepeatPurchase => 'Repeat purchase: the customer already has a delivery for this pairing (order #'
                .$this->contextValue($context, 'order', '?').', unit '.$this->contextValue($context, 'unit', '?').').',
            self::CustomerEmailMissing => 'Customer email missing: no email on the order.',
        };
    }

    /**
     * The plain next step shown to the admin beside the message.
     */
    public function nextStep(): string
    {
        return match ($this) {
            self::CampaignKeyMissing => 'Find which campaign the customer came from, re-pair this delivery to that campaign\'s product, then release it.',
            self::CampaignKeyUnknown => 'Check the key for a typo or a deleted campaign, re-pair this delivery to the right campaign product, then release it.',
            self::CampaignInactive => 'Decide whether this purchase should still be honoured. If so, re-pair it to an active campaign product and release it, otherwise cancel it.',
            self::ProductNotLinked => 'Link this product to the campaign and generate its response, then release this delivery.',
            self::ResponseMissing => 'Generate or write the response for this campaign product, then release this delivery.',
            self::NotVipProduct => 'Add the vip tag to the product in Shopify and run the unlisted products sync, then release this delivery.',
            self::AmbiguousProduct => 'Remove the product from either the campaign or the reading flow, then release this delivery.',
            self::RepeatPurchase => 'Confirm the customer really wants another copy. Release to send it, or cancel it.',
            self::CustomerEmailMissing => 'Find the customer\'s email in Shopify, enter it on this delivery, then release it.',
        };
    }

    /**
     * @param  array<string,mixed>  $context
     */
    private function contextValue(array $context, string $name, string $fallback): string
    {
        $value = $context[$name] ?? null;

        return $value === null || $value === '' ? $fallback : (string) $value;
    }
}
