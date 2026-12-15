<?php

namespace App\Services\Funnels;

use App\Models\Funnels\Funnel;
use App\Models\Funnels\FunnelItem;
use App\Services\Bundles\BundleCatalogService;
use App\Services\Bundles\MapPriceLookup;
use App\Services\Bundles\ShopifyBundleCredentials;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Validates funnel input against live Shopify data and PKB rules, and persists it.
 */
class FunnelService
{
    public const STATUS_ACTIVE = 'ACTIVE';

    public const STATUS_UNLISTED = 'UNLISTED';

    public const STATUS_DRAFT = 'DRAFT';

    public const UNTITLED_DRAFT = 'Untitled funnel';

    public function __construct(
        protected BundleCatalogService $catalog,
        protected MapPriceLookup $mapPrices,
    ) {}

    /**
     * Resolve offer items against Shopify and run all business rules.
     *
     * @param  array  $data  validated input: items[], trigger, placements, settings (and `status` when saving)
     * @param  int|null  $funnelId  the funnel being saved or activated, so the shared discount's variant rule budget
     *                              leaves its stored version out and knows its current status; null for a new funnel
     * @return array{items: array, errors: array, warnings: array, totals: array}
     */
    public function prepare(array $data, ?int $funnelId = null): array
    {
        $errors = [];
        $warnings = [];
        $items = [];
        $rows = array_values($data['items'] ?? []);
        $settings = FunnelDefaults::merge('settings', $data['settings'] ?? []);
        $dropdown = $settings['variant_selection'] === Funnel::VARIANTS_DROPDOWN;

        $variants = $this->catalog->fetchVariants(array_column($rows, 'variant_id'));
        // In dropdown mode a product with several variants gets one stock warning for the product, not one per variant.
        $variantsPerProduct = array_count_values(array_filter(array_map(fn ($row) => $variants[$row['variant_id']]['product_id'] ?? null, $rows)));
        $productStock = [];
        // MAP: variant ID first, SKU second (ADR 0029).
        $mapByVariant = $this->mapPrices->forVariants($variants);
        $enforceMap = (bool) config('bundles.map.enforce');
        $requireAllMap = (bool) config('bundles.map.require_all_skus');

        foreach ($rows as $position => $row) {
            $variant = $variants[$row['variant_id']] ?? null;
            if (! $variant) {
                $errors[] = "An offer product no longer exists in Shopify ({$row['variant_id']}).";

                continue;
            }

            $label = $variant['product_title'].($variant['variant_title'] && $variant['variant_title'] !== 'Default Title' ? " ({$variant['variant_title']})" : '');
            $type = $row['discount_type'] ?? FunnelItem::PERCENTAGE;
            $value = (float) ($row['discount_value'] ?? 0);
            $price = (float) $variant['price'];
            $quantity = (int) ($row['quantity'] ?? 1);
            $maxQuantity = isset($row['max_quantity']) && $row['max_quantity'] !== '' && $row['max_quantity'] !== null
                ? (int) $row['max_quantity'] : null;

            if ($maxQuantity !== null && $maxQuantity < $quantity) {
                $errors[] = "{$label}: the max quantity must be at least the bundle quantity ({$quantity}).";
            }

            if ($variant['is_bundle']) {
                $errors[] = "{$label} is an old bundle product and can't be used in a funnel.";
            }
            if (! $variant['sku']) {
                $warnings[] = "{$label} has no SKU. The warehouse fulfils by SKU, so add one in Shopify (product → variant → SKU) before orders with this product are shipped.";
            }
            if ($type === FunnelItem::PERCENTAGE && ($value <= 0 || $value >= 100)) {
                $errors[] = "{$label}: the percentage discount must be between 0 and 100.";
            }
            // A fixed amount is taken off the product's line in the bundle (its bundle quantity together, once per
            // bundle). A percentage is off every unit of the line, so it needs no per-quantity check.
            if ($type === FunnelItem::FIXED && ($value <= 0 || $value >= $price * max(1, $quantity))) {
                $errors[] = $quantity > 1
                    ? sprintf('%s: the fixed discount must be more than 0 and less than %s (%d × %s).', $label, number_format($price * $quantity, 2), $quantity, number_format($price, 2))
                    : sprintf('%s: the fixed discount must be more than 0 and less than the price (%s).', $label, number_format($price, 2));
            }

            // MAP is checked on the price of one unit after the discount.
            $discounted = FunnelItem::discountedPrice($price, $type, $value, max(1, $quantity));

            // MAP: the price the customer pays after the bundle discount must not go below MAP.
            $sku = $variant['sku'];
            $map = $mapByVariant[$variant['variant_id']]['map_price'] ?? null;
            if ($map !== null) {
                if (round($discounted, 2) < $map) {
                    $message = sprintf('%s: the discounted price %s is below its MAP of %s.', $label, number_format($discounted, 2), number_format($map, 2));
                    if ($enforceMap) {
                        $errors[] = $message;
                    } else {
                        $warnings[] = $message;
                    }
                }
            } elseif ($type !== FunnelItem::NONE) {
                $message = $sku
                    ? "{$label}: no MAP price on file for SKU {$sku}."
                    : "{$label}: no MAP price on file for this variant (it has no SKU).";
                if ($requireAllMap) {
                    $errors[] = $message;
                } else {
                    $warnings[] = $message;
                }
            }

            // The storefront widget loads offer products from the Online Store; unpublished ones hide the offer.
            // Draft products are not on any channel yet, so only active and unlisted ones need the Online Store.
            $status = $variant['product_status'];
            if ($status !== self::STATUS_DRAFT && is_array($variant['channels'] ?? null) && ! in_array(BundleCatalogService::ONLINE_STORE, $variant['channels'], true)) {
                $errors[] = "{$label} isn't published on the Online Store sales channel, so customers can't see or buy it and the offer stays hidden. Publish it in Shopify (product → Sales channels) or pick another product.";
            }
            if ($status === self::STATUS_DRAFT) {
                $warnings[] = "{$label} is a draft product in Shopify. Customers can't buy it until it is made active or unlisted, so this offer stays hidden or unavailable until then.";
            } elseif (! in_array($status, [self::STATUS_ACTIVE, self::STATUS_UNLISTED], true)) {
                $warnings[] = "{$label} is {$status} in Shopify.";
            }
            $short = $variant['inventory_tracked'] && (int) $variant['inventory_quantity'] < $quantity;
            $continueSelling = (bool) ($variant['continue_selling'] ?? false);
            if ($dropdown && ($variantsPerProduct[$variant['product_id']] ?? 0) > 1) {
                $productStock[$variant['product_id']]['title'] = $variant['product_title'];
                $productStock[$variant['product_id']]['variants'][] = [
                    'label' => $label,
                    'stock' => (int) $variant['inventory_quantity'],
                    'short' => $short,
                    'sold_out' => $short && ! $continueSelling,
                ];
            } elseif ($short) {
                $warnings[] = $continueSelling
                    ? "{$label} has only {$variant['inventory_quantity']} in stock. \"Continue selling when out of stock\" is on, so the bundle can still be bought."
                    : "{$label} has only {$variant['inventory_quantity']} in stock and can't be sold below that (\"Continue selling when out of stock\" is off). Until it's restocked the bundle is hidden, or shown as unavailable when \"Hide out of stock\" is off.";
            }

            $items[] = [
                'product_id' => $variant['product_id'],
                'variant_id' => $variant['variant_id'],
                'product_title' => $variant['product_title'],
                'variant_title' => $variant['variant_title'],
                'handle' => $variant['product_handle'],
                'sku' => $sku,
                'image_url' => $variant['image_url'],
                'price' => $price,
                'quantity' => $quantity,
                'max_quantity' => $maxQuantity,
                'discount_type' => $type,
                'discount_value' => $type === FunnelItem::NONE ? 0 : $value,
                'position' => $position,
                'is_default' => (bool) ($row['is_default'] ?? false),
                'discounted' => $discounted,
                'discounted_line' => FunnelItem::discountedLine($price, $type, $type === FunnelItem::NONE ? 0 : $value, max(1, $quantity)),
                'stock' => $variant['inventory_tracked'] ? (int) $variant['inventory_quantity'] : null,
            ];
        }

        foreach ($productStock as $product) {
            $stock = collect($product['variants']);
            if ($stock->every(fn ($v) => $v['sold_out'])) {
                $warnings[] = "Every variant of {$product['title']} is sold out (\"Continue selling when out of stock\" is off). Until one is restocked the bundle is hidden, or shown as unavailable when \"Hide out of stock\" is off.";
            } elseif ($stock->contains('short', true)) {
                $short = $stock->where('short', true)->map(fn ($v) => "{$v['label']}: {$v['stock']} in stock")->implode(', ');
                $warnings[] = "Some variants of {$product['title']} are low or sold out ({$short}). Sold-out variants are left out of the dropdown, or shown as unavailable when \"Hide out of stock\" is off.";
            }
        }

        $productIds = array_unique(array_column($items, 'product_id'));
        if (count($rows) === 0) {
            $errors[] = 'Add at least one offer product.';
        } elseif ($items && count($productIds) < 2) {
            $errors[] = 'A bundle needs at least 2 different products. Variants of the same product count once.';
        }
        $maxProducts = (int) config('bundles.funnel.max_products');
        if (count($productIds) > $maxProducts) {
            $errors[] = sprintf('A funnel can have at most %d different products (this one has %d).', $maxProducts, count($productIds));
        }
        $maxItems = (int) config('bundles.funnel.max_items');
        if (count($items) > $maxItems) {
            $errors[] = sprintf('A funnel can have at most %d variants in total (this one has %d).', $maxItems, count($items));
        }
        if ($dropdown && ! FunnelDefaults::variantDropdownAvailable()) {
            $errors[] = 'Showing variants in a dropdown needs the function discount mode. Use separate lines for each variant, or switch the discount mode to function.';
        }
        if ($dropdown) {
            foreach (collect($items)->groupBy('product_id') as $group) {
                if ($group->where('is_default', true)->count() > 1) {
                    $errors[] = "{$group->first()['product_title']}: only one variant can be the default.";
                }
            }
        }
        if ($items && collect($items)->every(fn ($i) => $i['discount_type'] === FunnelItem::NONE)) {
            $warnings[] = 'No product has a discount, so no discount will show at checkout.';
        }
        if (count(array_unique(array_column($items, 'variant_id'))) !== count($items)) {
            $errors[] = 'The same product variant was added twice. Increase its quantity instead.';
        }

        $trigger = FunnelDefaults::merge('trigger', $data['trigger'] ?? []);
        $hasTrigger = $trigger['all'] || ($trigger['cart_value']['enabled'] ?? false)
            || $trigger['products'] || $trigger['collections'] || $trigger['tags'];
        if (! $hasTrigger) {
            $errors[] = 'Choose when the offer should appear (Trigger step).';
        }
        if (($trigger['cart_value']['enabled'] ?? false) && (float) ($trigger['cart_value']['min'] ?? 0) <= 0) {
            $errors[] = 'Enter a cart value greater than 0 for the cart value trigger.';
        }

        $placements = FunnelDefaults::merge('placements', $data['placements'] ?? []);
        if (! ($placements['product_page']['enabled'] ?? false) && ! ($placements['cart_page']['enabled'] ?? false)) {
            $errors[] = 'Choose at least one page to show the offer on (product page or cart page).';
        }

        if ($settings['starts_at'] && $settings['ends_at'] && strtotime($settings['ends_at']) <= strtotime($settings['starts_at'])) {
            $errors[] = 'The schedule end date must be after the start date.';
        }

        if (FunnelDefaults::sharedDiscountMode()) {
            // Shared discount mode (ADR 0032): the limit is on each variant's rule list, which every funnel sharing
            // the variant adds to. Only a funnel that is, or is becoming, active adds to it.
            $budget = app(VariantRuleBuilder::class)->budget($funnelId, $items, $settings, (array) ($data['translations'] ?? []));
            $functionConfig = ['bytes' => $budget['largest'], 'max' => $budget['max']];
            if ($this->isOrBecomesActive($data, $funnelId)) {
                foreach ($budget['violations'] as $violation) {
                    $errors[] = sprintf(
                        '%s would be in %d active funnels and its rules would use about %s bytes; the limit is %s. Pause another funnel that uses it or remove it from this one.',
                        $violation['title'],
                        $violation['funnels'],
                        number_format($violation['bytes']),
                        number_format($violation['max']),
                    );
                }
            }
        } else {
            $functionConfig = $this->functionConfigSize($items, $settings, (array) ($data['translations'] ?? []));
            if ($functionConfig['bytes'] !== null && $functionConfig['bytes'] > $functionConfig['max']) {
                $errors[] = sprintf(
                    'This funnel is too big for the bundle discount to read (about %s bytes, the limit is %s). Remove some variants or products.',
                    number_format($functionConfig['bytes']),
                    number_format($functionConfig['max']),
                );
            }
        }

        // Totals are what the shopper sees first: each Offer Product at its Default Offer Item.
        $offerProducts = $this->offerProducts($items, $settings['variant_selection']);
        $defaults = array_column($offerProducts, 'default');
        $total = round(array_sum(array_map(fn ($i) => $i['price'] * $i['quantity'], $defaults)), 2);
        $discountedTotal = round(array_sum(array_column($defaults, 'discounted_line')), 2);

        return [
            'items' => $items,
            'errors' => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
            'totals' => [
                'total' => $total,
                'discounted' => $discountedTotal,
                'savings' => round($total - $discountedTotal, 2),
                'savings_pct' => $total > 0 ? round(($total - $discountedTotal) / $total * 100, 1) : 0,
                // Complete bundles the tracked stock allows; null when nothing is tracked
                'bundle_stock' => $this->bundleStock($offerProducts),
            ],
            'function_config' => $functionConfig,
        ];
    }

    /**
     * The config the bundle Discount Function reads (a metafield on the discount). The same builder serves the
     * size check on save and the sync, so what is checked is what is published.
     *
     * @param  array<string, mixed>  $settings  merged funnel settings
     * @param  iterable<int, FunnelItem|array<string, mixed>>  $items
     * @param  Closure(string, float): string  $message  the per-line discount label for a type and value
     * @return array{funnel_id: int|null, single: bool, mode: string, items: array, offer_products: array}
     */
    public function functionConfig(?int $funnelId, array $settings, iterable $items, Closure $message): array
    {
        $rows = collect($items)->map(fn ($i) => $i instanceof Model ? $i->attributesToArray() : $i)->values()->all();
        $line = fn (array $i) => [
            'variant_id' => $i['variant_id'],
            'qty' => (int) $i['quantity'],
            'type' => $i['discount_type'],
            'value' => (float) $i['discount_value'],
            'message' => $i['discount_type'] === FunnelItem::NONE ? null : $message($i['discount_type'], (float) $i['discount_value']),
        ];

        return [
            'funnel_id' => $funnelId,
            'single' => (bool) $settings['allow_single'],
            'mode' => $settings['variant_selection'],
            'items' => array_map($line, $rows),
            // The Offer Products (ADR 0031): the bundle is complete when each has one of its variants in the cart.
            // In separate mode every variant is its own single-variant product.
            'offer_products' => array_map(fn ($p) => [
                'product_id' => $p['product_id'],
                'variants' => array_map($line, $p['items']),
            ], $this->offerProducts($rows, $settings['variant_selection'])),
        ];
    }

    /**
     * @param  array<string, mixed>  $config  from functionConfig()
     */
    public function functionConfigJson(array $config): string
    {
        return json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The "BUNDLE OFFER 10% OFF" text of one line; the template is the funnel's `discount_title` text.
     *
     * @param  Closure(float): string  $money  formats a fixed amount
     */
    public static function discountLabel(string $template, string $type, float $value, Closure $money): string
    {
        $amount = $type === FunnelItem::PERCENTAGE
            ? rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.').'%'
            : $money($value);

        return mb_substr(str_replace('{{DISCOUNT}}', $amount, $template), 0, 255);
    }

    /**
     * The size of the Function config this funnel would publish, or null bytes when none is published (the native
     * discount mode, or no line has a discount). A fixed amount is counted with a three-letter currency prefix
     * because the shop's currency is only looked up when syncing; the sync checks the exact size again.
     *
     * @param  array<int, array<string, mixed>>  $items  prepared items
     * @param  array<string, mixed>  $settings  merged funnel settings
     * @param  array<string, mixed>  $translations
     * @return array{bytes: int|null, max: int}
     */
    protected function functionConfigSize(array $items, array $settings, array $translations): array
    {
        $max = (int) config('bundles.funnel.function_config_max_bytes');
        $discounted = collect($items)->contains(fn ($i) => $i['discount_type'] !== FunnelItem::NONE);

        if (! $items || ! $discounted || config('bundles.discount_mode', 'function') !== 'function') {
            // (shared mode never gets here: prepare() checks the variant rules instead)
            return ['bytes' => null, 'max' => $max];
        }

        $template = $translations['discount_title'] ?? FunnelDefaults::translations()['discount_title'];
        $config = $this->functionConfig(
            99999999, // a funnel id is not known before the first save: assume a long one
            $settings,
            $items,
            fn (string $type, float $value) => self::discountLabel($template, $type, $value, fn (float $amount) => 'GBP '.number_format($amount, 2, '.', '')),
        );

        return ['bytes' => strlen($this->functionConfigJson($config)), 'max' => $max];
    }

    /**
     * Whether the funnel is active after this save: the status being saved, else the stored one.
     *
     * @param  array<string, mixed>  $data
     */
    protected function isOrBecomesActive(array $data, ?int $funnelId): bool
    {
        $status = $data['status'] ?? ($funnelId ? Funnel::query()->whereKey($funnelId)->value('status') : null);

        return $status === Funnel::ACTIVE;
    }

    /**
     * MIN over Offer Products of the best (stock / bundle quantity) among their variants. A product with an
     * untracked variant never runs out, so it does not limit the bundle.
     *
     * @param  array<int, array{items: array<int, array<string, mixed>>}>  $offerProducts
     */
    protected function bundleStock(array $offerProducts): ?int
    {
        $counts = [];
        foreach ($offerProducts as $product) {
            $perVariant = array_map(
                fn ($i) => $i['stock'] === null ? null : intdiv(max(0, $i['stock']), max(1, $i['quantity'])),
                $product['items'],
            );
            if (! in_array(null, $perVariant, true)) {
                $counts[] = max($perVariant);
            }
        }

        return $counts ? min($counts) : null;
    }

    /**
     * Persist a prepared funnel (create or update). Does not talk to Shopify.
     */
    public function save(?Funnel $funnel, array $data, array $prepared): Funnel
    {
        $variantSelection = FunnelDefaults::merge('settings', $data['settings'] ?? [])['variant_selection'];
        $prepared['items'] = $this->arrangeItems($prepared['items'], $variantSelection);

        return DB::transaction(function () use ($funnel, $data, $prepared) {
            $attributes = [
                'name' => $data['name'],
                'trigger' => FunnelDefaults::merge('trigger', $data['trigger'] ?? []),
                'placements' => FunnelDefaults::merge('placements', $data['placements'] ?? []),
                'settings' => FunnelDefaults::merge('settings', $data['settings'] ?? []),
                'design' => FunnelDefaults::merge('design', $data['design'] ?? []),
                'translations' => FunnelDefaults::merge('translations', $data['translations'] ?? []),
                'sync_status' => 'pending',
                'needs_review' => false,
                'review_reason' => null,
            ];
            if (isset($data['status'])) {
                $attributes['status'] = $data['status'];
            }

            if ($funnel) {
                $funnel->update($attributes);
            } else {
                $funnel = Funnel::create($attributes + [
                    'shop_domain' => app(ShopifyBundleCredentials::class)->shopDomain(),
                    'status' => $data['status'] ?? Funnel::INACTIVE,
                ]);
            }

            $funnel->items()->delete();
            foreach ($prepared['items'] as $item) {
                unset($item['discounted'], $item['discounted_line'], $item['stock']);
                $funnel->items()->create($item);
            }

            return $funnel->load('items');
        });
    }

    /**
     * Save one wizard step of a draft funnel (ADR 0030). Shape-only: nothing has to be complete.
     * Sections present in $data replace the stored ones, absent sections are untouched. Items are
     * resolved through Shopify so their snapshots are always complete; Shopify is not called otherwise,
     * and nothing is synced to Shopify.
     *
     * @param  array  $data  validated, partial: name, items, trigger, placements, settings, design, translations, draft_step
     *
     * @throws ValidationException when an offer product no longer exists in Shopify
     */
    public function saveDraft(?Funnel $funnel, array $data): Funnel
    {
        $items = array_key_exists('items', $data) ? $this->draftItems((array) $data['items']) : null;
        if ($items !== null) {
            // A draft that sends only items keeps the funnel's stored Variant Selection.
            $variantSelection = $data['settings']['variant_selection']
                ?? $funnel?->settings['variant_selection']
                ?? FunnelDefaults::variantSelection();
            $items = $this->arrangeItems($items, $variantSelection);
        }

        return DB::transaction(function () use ($funnel, $data, $items) {
            $attributes = [];
            foreach (['trigger', 'placements', 'settings', 'design', 'translations'] as $section) {
                if (array_key_exists($section, $data)) {
                    $attributes[$section] = FunnelDefaults::merge($section, $data[$section]);
                }
            }

            $name = trim((string) ($data['name'] ?? ''));
            if ($funnel === null || $name !== '') {
                $attributes['name'] = $name !== '' ? $name : self::UNTITLED_DRAFT;
            }

            // The furthest step reached; it never goes back.
            $step = max((int) ($funnel?->draft_step ?? 0), (int) ($data['draft_step'] ?? 0));
            if ($step > 0) {
                $attributes['draft_step'] = $step;
            } elseif ($funnel === null) {
                $attributes['draft_step'] = 1;
            }

            if ($funnel) {
                $funnel->update($attributes);
            } else {
                $funnel = Funnel::create($attributes + [
                    'trigger' => FunnelDefaults::trigger(),
                    'placements' => FunnelDefaults::placements(),
                    'settings' => FunnelDefaults::settings(),
                    'design' => FunnelDefaults::design(),
                    'translations' => FunnelDefaults::translations(),
                    'shop_domain' => app(ShopifyBundleCredentials::class)->shopDomain(),
                    'status' => Funnel::INACTIVE,
                    'sync_status' => 'pending',
                ]);
            }

            if ($items !== null) {
                $funnel->items()->delete();
                foreach ($items as $item) {
                    $funnel->items()->create($item);
                }
            }

            return $funnel->load('items');
        });
    }

    /**
     * Resolve draft items against Shopify into complete snapshot rows.
     *
     * @throws ValidationException
     */
    protected function draftItems(array $rows): array
    {
        $rows = array_values($rows);
        if (! $rows) {
            return [];
        }

        $variants = $this->catalog->fetchVariants(array_column($rows, 'variant_id'));
        $items = [];

        foreach ($rows as $position => $row) {
            $variant = $variants[$row['variant_id']] ?? null;
            if (! $variant) {
                throw ValidationException::withMessages([
                    "items.{$position}.variant_id" => "An offer product no longer exists in Shopify ({$row['variant_id']}). Remove it and choose another.",
                ]);
            }

            $type = $row['discount_type'] ?? FunnelItem::PERCENTAGE;
            $maxQuantity = isset($row['max_quantity']) && $row['max_quantity'] !== '' ? (int) $row['max_quantity'] : null;

            $items[] = [
                'product_id' => $variant['product_id'],
                'variant_id' => $variant['variant_id'],
                'product_title' => $variant['product_title'],
                'variant_title' => $variant['variant_title'],
                'handle' => $variant['product_handle'],
                'sku' => $variant['sku'],
                'image_url' => $variant['image_url'],
                'price' => (float) $variant['price'],
                'quantity' => (int) ($row['quantity'] ?? 1),
                'max_quantity' => $maxQuantity,
                'discount_type' => $type,
                'discount_value' => $type === FunnelItem::NONE ? 0 : (float) ($row['discount_value'] ?? 0),
                'position' => $position,
                'is_default' => (bool) ($row['is_default'] ?? false),
            ];
        }

        return $items;
    }

    /**
     * Order a funnel's Offer Items for storing (ADR 0031). In `dropdown` mode the variants of one product are
     * kept together, in order of the product's first appearance, positions run on from 0, and exactly one
     * Offer Item per product is flagged as the default (the flagged one, else the first). In `separate` mode
     * the items are left as they are.
     *
     * @param  array<int, array<string, mixed>>  $items  rows with product_id, variant_id, position, is_default
     * @return array<int, array<string, mixed>>
     *
     * @throws ValidationException when a product has more than one default
     */
    public function arrangeItems(array $items, string $variantSelection): array
    {
        $items = array_values($items);
        if ($variantSelection !== Funnel::VARIANTS_DROPDOWN) {
            return $items;
        }

        $byProduct = [];
        foreach ($items as $index => $item) {
            $byProduct[$item['product_id']][$index] = $item;
        }

        $arranged = [];
        foreach ($byProduct as $rows) {
            $flagged = array_keys(array_filter($rows, fn ($row) => ! empty($row['is_default'])));
            if (count($flagged) > 1) {
                throw ValidationException::withMessages([
                    "items.{$flagged[1]}.is_default" => 'Only one variant of a product can be its default.',
                ]);
            }

            $defaultIndex = $flagged[0] ?? array_key_first($rows);
            foreach ($rows as $index => $row) {
                $row['is_default'] = $index === $defaultIndex;
                $row['position'] = count($arranged);
                $arranged[] = $row;
            }
        }

        return $arranged;
    }

    /**
     * The Offer Products of a funnel's Offer Items: in `dropdown` mode one per product (variants grouped,
     * products in order of first appearance), in `separate` mode one per variant. Each carries its items and
     * its Default Offer Item (the flagged one, else the first).
     *
     * @param  iterable<int, FunnelItem|array<string, mixed>>  $items  models or rows with product_id, variant_id, is_default
     * @return array<int, array{product_id: string, default_variant_id: string, default: array<string, mixed>, items: array<int, array<string, mixed>>}>
     */
    public function offerProducts(iterable $items, string $variantSelection): array
    {
        $rows = collect($items)
            ->map(fn ($item) => $item instanceof FunnelItem ? $item->attributesToArray() : $item)
            ->values();

        $groups = $variantSelection === Funnel::VARIANTS_DROPDOWN
            ? $rows->groupBy('product_id')->values()
            : $rows->map(fn ($row) => collect([$row]));

        return $groups->map(function ($group) {
            $default = $group->firstWhere('is_default', true) ?? $group->first();

            return [
                'product_id' => $group->first()['product_id'],
                'default_variant_id' => $default['variant_id'],
                'default' => $default,
                'items' => $group->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * Copy a funnel (inactive, no discounts yet).
     */
    public function duplicate(Funnel $funnel): Funnel
    {
        return DB::transaction(function () use ($funnel) {
            $copy = $funnel->replicate(['discount_ids', 'synced_variant_ids', 'last_synced_at', 'last_sync_error', 'bundle_id']);
            $copy->name = mb_substr($funnel->name.' (Copy)', 0, 255);
            $copy->status = Funnel::INACTIVE;
            $copy->sync_status = 'pending';
            $copy->discount_ids = [];
            $copy->synced_variant_ids = [];
            $copy->save();

            foreach ($funnel->items as $item) {
                $copy->items()->create($item->only($item->getFillable()));
            }

            return $copy->load('items');
        });
    }
}
