<?php

namespace App\Services\Funnels;

use App\Models\Funnels\Funnel;

/**
 * Defaults for every funnel section, and a merge that keeps only known keys.
 * Texts follow the reference app (UFE) wording.
 */
class FunnelDefaults
{
    public static function trigger(): array
    {
        return [
            'all' => false,
            'cart_value' => ['enabled' => false, 'min' => 0],
            'products' => [],  // [{id, title, image, handle}]
            'collections' => [],  // [{id, title}]
            'tags' => [],  // ["tag"]
        ];
    }

    public static function placements(): array
    {
        return [
            'product_page' => ['enabled' => true, 'style' => 'inpage', 'popup_on_add_to_cart' => false], // style: inpage | popup; the flag adds a popup on Add To Cart to an inpage offer
            'cart_page' => ['enabled' => false],                     // popup
        ];
    }

    public static function settings(): array
    {
        return [
            'hide_out_of_stock' => true,
            'show_compare_price' => true,
            'hide_once_rejected' => false,
            'allow_single' => false,       // popups: each offer product can also be added on its own (regular price)
            'after_accept' => 'cart',      // cart | checkout | stay
            'reject_behaviour' => 'continue',  // continue | checkout (cart popup)
            'popup_delay' => 0,           // seconds
            'variant_selection' => static::variantSelection(), // dropdown | separate (ADR 0031)
            'combine_with_order_discounts' => true,
            'combine_with_shipping_discounts' => true,
            'starts_at' => null,        // ISO 8601
            'ends_at' => null,
        ];
    }

    public static function design(): array
    {
        return [
            'font' => 'inherit',   // inherit | system
            'image_fit' => 'contain',   // contain | cover
            'radius' => 8,
            'primary' => '#4f7cff',
            'accept_bg' => '#4f7cff',
            'accept_text' => '#ffffff',
            'reject_bg' => 'transparent',
            'reject_text' => '#cfd6f5',
            'sale_price' => '#ffffff',
            'compare_price' => '#fe38db',
            'title_color' => '#c7ccd8',
            'text_color' => '#ffffff',
            'badge_bg' => 'transparent',
            'badge_text' => '#ffffff',
            'card_bg' => '#0c1b3f',
            'popup_bg' => '#0c1b3f',
            'border_color' => '#1c2a5e',
            'custom_css' => static::scottCustomCss(),
        ];
    }

    /**
     * The Scott theme's extra styles: gradient accept button and divider, outlined badge, flat cards, dark dropdown.
     */
    public static function scottCustomCss(): string
    {
        $gradient = 'linear-gradient(90deg, #4a7ff4 0%, #aa57e7 50%, #e2197d 100%)';

        return implode("\n", [
            ".zbf-accept { background: {$gradient}; border: 0; border-radius: 8px; }",
            ".zbf-divider span { background: {$gradient}; padding: 0.25rem 1rem; border-radius: 999px; }",
            '.zbf-badge { background: transparent; border: 1px solid rgba(255,255,255,.2); border-radius: 999px; padding: 0 .8rem; }',
            '.zbf-card { box-shadow: none; }',
            '.zbf-variant-select { background: #000; color: #fff; border: 1px solid #fff; border-radius: 4px; }',
        ]);
    }

    public static function translations(): array
    {
        return [
            'title' => 'Save even more with this bundle',
            'popup_title' => "Congrats!! 🎉 You've unlocked a bundle offer!",
            'bundle_badge' => 'BUNDLE OFFER',
            'save_text' => 'Save {{DISCOUNT}}',
            'total_text' => 'Total',
            'accept_button' => 'Yes, I want',
            'bundle_button' => 'Add bundle to cart',
            'reject_button' => 'No, thanks',
            'added_text' => 'Added to cart',
            'sold_out_text' => 'Sold out',
            'unavailable_text' => 'Currently unavailable',
            'single_button' => 'Add',
            'single_added' => 'Added',
            'remove_bundle' => 'Remove bundle',
            'removed_text' => 'A bundle product was removed, so the rest of the bundle was removed too.',
            'max_text' => "You've reached the maximum quantity for this product.",
            'min_text' => "This product can't go below its minimum quantity in the bundle.",
            'discount_title' => 'BUNDLE OFFER {{DISCOUNT}} OFF', // shown on each line at checkout
            'variant_label' => 'Choose an option',              // placeholder of the variant dropdown
        ];
    }

    /**
     * Whether a funnel can show a product's variants in a dropdown at all: only the function discount mode can tell a
     * complete bundle. Separate from what new funnels start with (`variantSelection()`).
     */
    public static function variantDropdownAvailable(): bool
    {
        return static::functionDiscountMode();
    }

    /**
     * The bundle Discount Function runs the discount: one per funnel (`function`) or shared by all funnels
     * (`shared`, ADR 0032).
     */
    public static function functionDiscountMode(): bool
    {
        return in_array(config('bundles.discount_mode', 'function'), ['function', 'shared'], true);
    }

    /**
     * The shared bundle discount mode (ADR 0032): the funnel's rules live on its variants, not on a discount.
     */
    public static function sharedDiscountMode(): bool
    {
        return config('bundles.discount_mode', 'function') === 'shared';
    }

    /**
     * How a new funnel shows a product's variants. The dropdown needs the function discount mode (it has to
     * tell a complete bundle), so any other mode is always `separate`.
     */
    public static function variantSelection(): string
    {
        if (! static::variantDropdownAvailable()) {
            return Funnel::VARIANTS_SEPARATE;
        }

        return config('bundles.funnel.variant_selection') === Funnel::VARIANTS_DROPDOWN
            ? Funnel::VARIANTS_DROPDOWN
            : Funnel::VARIANTS_SEPARATE;
    }

    /**
     * Merge input over defaults, keeping only known keys (nested one level for trigger/placements).
     */
    public static function merge(string $section, ?array $input): array
    {
        $defaults = static::{$section}();
        $input = $input ?? [];
        $result = [];

        foreach ($defaults as $key => $default) {
            $value = $input[$key] ?? $default;
            if (is_array($default) && ! array_is_list($default) && is_array($value)) {
                $value = array_merge($default, array_intersect_key($value, $default));
            }
            $result[$key] = $value;
        }

        return $result;
    }
}
