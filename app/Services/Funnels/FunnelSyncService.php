<?php

namespace App\Services\Funnels;

use App\Jobs\Funnels\SyncFunnelRulesJob;
use App\Models\Bundles\BundleSyncLog;
use App\Models\Funnels\Funnel;
use App\Models\Funnels\FunnelItem;
use App\Services\Bundles\Gid;
use App\Services\Bundles\ShopifyAdminClient;
use App\Services\Bundles\ShopifyApiException;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Pushes funnels to Shopify:
 *  1. The discount (config bundles.discount_mode):
 *     - function (default): one automatic app discount per funnel, run by the app's Discount Function
 *       (extensions/bundle-discount). Its metafield holds the funnel's products and discounts; the
 *       function discounts the bundle lines only when the whole bundle is in the cart.
 *     - native: Shopify basic automatic discounts, one per discount group ("minimum quantity" rule).
 *     Each bundle line shows a label like "BUNDLE OFFER 10% OFF" in the cart and at checkout.
 *  2. The storefront config (all live funnels) as an app-owned metafield, read by the theme blocks.
 */
class FunnelSyncService
{
    public const CONFIG_NAMESPACE = 'zymox_funnels';

    public const CONFIG_KEY = 'config';

    public const FUNCTION_CONFIG_KEY = 'function-config';

    protected array $steps = [];

    public function __construct(
        protected ShopifyAdminClient $client,
        protected FunnelService $funnels,
        protected VariantRuleSync $rules,
        protected SharedDiscountService $sharedDiscounts,
    ) {}

    /**
     * Recreate the funnel's discounts and republish the storefront config. In the shared discount mode (ADR 0032)
     * there is no discount of its own: the funnel's Variant Rules are written instead (see syncRules()).
     */
    public function sync(Funnel $funnel, string $operation = 'sync'): void
    {
        if (FunnelDefaults::sharedDiscountMode()) {
            SyncFunnelRulesJob::dispatch($funnel->id, $operation);

            return;
        }

        $this->run($funnel, $operation, function () use ($funnel) {
            $funnel->loadMissing('items');
            if ($funnel->isActive() && config('bundles.discount_mode', 'function') === 'function') {
                $this->assertFunctionConfigFits($funnel);
            }
            $this->deleteDiscounts($funnel);

            if ($funnel->isActive()) {
                $this->createDiscounts($funnel);
            }

            $this->publishConfig();
        });
    }

    /**
     * Remove the funnel's discounts (on delete) and republish without it.
     */
    public function remove(Funnel $funnel): void
    {
        if (FunnelDefaults::sharedDiscountMode()) {
            SyncFunnelRulesJob::dispatch($funnel->id, 'delete');

            return;
        }

        $this->run($funnel, 'delete', function () use ($funnel) {
            $this->deleteDiscounts($funnel);
            $this->publishConfig(excludeId: $funnel->id);
        }, markSynced: false);
    }

    /**
     * Shared discount mode: write the funnel's Variant Rules to its variants and republish the storefront config.
     * Runs one at a time per shop; the lock covers reading the database through the last write, so two funnels that
     * share a variant can never overwrite each other with a stale list. Called by SyncFunnelRulesJob.
     *
     * @throws ShopifyApiException when the lock can't be had in time, or Shopify refuses a write
     */
    public function syncRules(Funnel $funnel, string $operation): void
    {
        $deleting = $operation === 'delete';

        try {
            Cache::lock($this->ruleLockName(), 300)->block(max(0, (int) config('bundles.funnel.rule_sync_lock_wait', 60)), function () use ($funnel, $operation, $deleting) {
                $this->run($funnel, $operation, function () use ($funnel, $deleting) {
                    $funnel->loadMissing('items');
                    // The class's discount comes first: a funnel never has rules for a class that has no discount.
                    if (! $deleting && $funnel->isActive() && $funnel->items->contains(fn ($i) => $i->discount_type !== FunnelItem::NONE)) {
                        $combineClass = VariantRuleBuilder::combineClass(FunnelDefaults::merge('settings', $funnel->settings));
                        $this->sharedDiscounts->ensure($combineClass);
                        $this->step('Shared bundle discount ready: '.SharedDiscountService::title($combineClass));
                    }

                    $this->rules->write($funnel, $deleting, $this->moneyFormatter(), fn (string $message) => $this->step($message));
                    // Last, and only when every write succeeded: the widget must not offer a discount that is not ready.
                    $this->publishConfig(excludeId: $deleting ? $funnel->id : null);
                }, markSynced: ! $deleting);
            });
        } catch (LockTimeoutException) {
            throw new ShopifyApiException('Another funnel is syncing to Shopify. Try again in a moment.');
        }
    }

    /**
     * The lock that serializes rule syncs of this shop.
     */
    public function ruleLockName(): string
    {
        return 'funnels:rules:'.md5($this->client->credentials()->shopDomain());
    }

    /**
     * Formats a fixed amount in the shop currency, as the discount labels show it.
     *
     * @return Closure(float): string
     */
    public function moneyFormatter(): Closure
    {
        return fn (float $amount): string => $this->money($amount);
    }

    /**
     * Group items by identical discount; each group becomes one automatic discount.
     *
     * @return array<int, array{type: string, value: float, items: array}>
     */
    public function discountGroups(Funnel $funnel): array
    {
        // Basic discounts take a fixed amount off each unit: use the per-unit share of the line amount.
        $perUnit = fn ($i) => $i->discount_type === FunnelItem::FIXED
            ? round((float) $i->discount_value / max(1, (int) $i->quantity), 2)
            : (float) $i->discount_value;

        return $funnel->items
            ->reject(fn ($i) => $i->discount_type === FunnelItem::NONE || (float) $i->discount_value <= 0)
            ->groupBy(fn ($i) => $i->discount_type.':'.number_format($perUnit($i), 2, '.', ''))
            ->map(fn ($items) => [
                'type' => $items->first()->discount_type,
                'value' => $perUnit($items->first()),
                'items' => $items->values()->all(),
            ])
            ->values()
            ->all();
    }

    public function discountTitle(Funnel $funnel, string $type, float $value): string
    {
        $template = $funnel->translations['discount_title'] ?? FunnelDefaults::translations()['discount_title'];

        return FunnelService::discountLabel($template, $type, $value, fn (float $amount) => $this->money($amount));
    }

    // ------------------------------------------------------------------

    protected function createDiscounts(Funnel $funnel): void
    {
        if (config('bundles.discount_mode', 'function') === 'function') {
            $this->createFunctionDiscount($funnel);

            return;
        }

        $settings = FunnelDefaults::merge('settings', $funnel->settings);
        $ids = [];

        foreach ($this->discountGroups($funnel) as $group) {
            $minQuantity = array_sum(array_map(fn ($i) => (int) $i->quantity, $group['items']));
            $value = $group['type'] === FunnelItem::PERCENTAGE
                ? ['percentage' => round($group['value'] / 100, 4)]
                : ['discountAmount' => ['amount' => number_format($group['value'], 2, '.', ''), 'appliesOnEachItem' => true]];

            $input = [
                'title' => $this->discountTitle($funnel, $group['type'], $group['value']),
                'startsAt' => $settings['starts_at'] ?: now()->toIso8601String(),
                'endsAt' => $settings['ends_at'] ?: null,
                'combinesWith' => [
                    'productDiscounts' => true,
                    'orderDiscounts' => (bool) $settings['combine_with_order_discounts'],
                    'shippingDiscounts' => (bool) $settings['combine_with_shipping_discounts'],
                ],
                'minimumRequirement' => ['quantity' => ['greaterThanOrEqualToQuantity' => (string) max(1, $minQuantity)]],
                'customerGets' => [
                    'value' => $value,
                    'items' => ['products' => ['productVariantsToAdd' => array_map(fn ($i) => $i->variant_id, $group['items'])]],
                ],
            ];

            $ids[] = $this->createDiscount($funnel, $input);
        }

        $funnel->forceFill(['discount_ids' => $ids])->saveQuietly();
        $this->step(count($ids) ? 'Created '.count($ids).' automatic discount(s): '.implode(', ', array_map(fn ($g) => $this->discountTitle($funnel, $g['type'], $g['value']), $this->discountGroups($funnel))) : 'No discount (no product has a discount)');
    }

    /**
     * One automatic app discount for the whole funnel, run by the bundle Discount Function.
     */
    protected function createFunctionDiscount(Funnel $funnel): void
    {
        $settings = FunnelDefaults::merge('settings', $funnel->settings);
        $config = $this->funnels->functionConfig(
            $funnel->id,
            $settings,
            $funnel->items,
            fn (string $type, float $value) => $this->discountTitle($funnel, $type, $value),
        );

        $labels = array_values(array_unique(array_filter(array_column($config['items'], 'message'))));
        if (! $labels) {
            $funnel->forceFill(['discount_ids' => []])->saveQuietly();
            $this->step('No discount (no product has a discount)');

            return;
        }

        $input = [
            'title' => mb_substr('Scott bundle: '.$funnel->name, 0, 255),
            'functionHandle' => config('bundles.discount_function_handle', 'bundle-discount'),
            'discountClasses' => ['PRODUCT'],
            'startsAt' => $settings['starts_at'] ?: now()->toIso8601String(),
            'endsAt' => $settings['ends_at'] ?: null,
            'combinesWith' => [
                'productDiscounts' => true,
                'orderDiscounts' => (bool) $settings['combine_with_order_discounts'],
                'shippingDiscounts' => (bool) $settings['combine_with_shipping_discounts'],
            ],
            'metafields' => [[
                'namespace' => self::CONFIG_NAMESPACE,
                'key' => self::FUNCTION_CONFIG_KEY,
                'type' => 'json',
                'value' => $this->funnels->functionConfigJson($config),
            ]],
        ];

        $data = $this->client->query(<<<'GQL'
            mutation($discount: DiscountAutomaticAppInput!) {
                discountAutomaticAppCreate(automaticAppDiscount: $discount) {
                    automaticAppDiscount { discountId }
                    userErrors { field message code }
                }
            }
        GQL, ['discount' => $input]);

        $errors = $data['discountAutomaticAppCreate']['userErrors'] ?? [];
        if ($errors) {
            $message = collect($errors)->pluck('message')->implode('; ');
            $lower = strtolower($message);
            if (str_contains($lower, 'function') || str_contains($lower, 'plus')) {
                $message .= ' The bundle discount runs as a Shopify Function: deploy the app (npm run deploy). On a live store, custom apps need Shopify Plus to run it; otherwise set BUNDLE_DISCOUNT_MODE=native.';
            }
            throw new ShopifyApiException('discountAutomaticAppCreate: '.$message);
        }

        $id = $data['discountAutomaticAppCreate']['automaticAppDiscount']['discountId'];
        $funnel->forceFill(['discount_ids' => [$id]])->saveQuietly();
        $this->step(sprintf('Created the bundle discount (applies only to the complete bundle of %d product(s)): %s', count($config['offer_products']), implode(', ', $labels)));
    }

    /**
     * Shopify does not pass a Function config over the size limit to the Function, so a bundle discount with one
     * would silently never apply. Refuse before anything is deleted or created, so a live discount is kept.
     */
    protected function assertFunctionConfigFits(Funnel $funnel): void
    {
        $settings = FunnelDefaults::merge('settings', $funnel->settings);
        $config = $this->funnels->functionConfig(
            $funnel->id,
            $settings,
            $funnel->items,
            fn (string $type, float $value) => $this->discountTitle($funnel, $type, $value),
        );
        $max = (int) config('bundles.funnel.function_config_max_bytes');
        $bytes = strlen($this->funnels->functionConfigJson($config));

        if ($bytes > $max && array_filter(array_column($config['items'], 'message'))) {
            throw new ShopifyApiException(sprintf(
                'The bundle discount config is %s bytes, over the %s byte limit the Shopify Function can read. Remove some variants or products from this funnel.',
                number_format($bytes),
                number_format($max),
            ));
        }
    }

    protected function createDiscount(Funnel $funnel, array $input): string
    {
        $mutation = <<<'GQL'
            mutation($discount: DiscountAutomaticBasicInput!) {
                discountAutomaticBasicCreate(automaticBasicDiscount: $discount) {
                    automaticDiscountNode { id }
                    userErrors { field message code }
                }
            }
        GQL;

        $data = $this->client->query($mutation, ['discount' => $input]);
        $errors = $data['discountAutomaticBasicCreate']['userErrors'] ?? [];

        // Titles are shared between funnels ("BUNDLE OFFER 10% OFF"); if Shopify wants it unique, add the funnel name.
        if ($errors && collect($errors)->contains(fn ($e) => str_contains(strtolower($e['message'] ?? ''), 'title'))) {
            $input['title'] = mb_substr($input['title'].' · '.$funnel->name, 0, 255);
            $data = $this->client->query($mutation, ['discount' => $input]);
            $errors = $data['discountAutomaticBasicCreate']['userErrors'] ?? [];
        }

        if ($errors) {
            $message = collect($errors)->pluck('message')->implode('; ');
            if (str_contains(strtolower($message), 'limit') || str_contains(strtolower($message), 'maximum')) {
                $message .= ' Shopify allows about 25 active automatic discounts per store. Pause another funnel or merge discounts.';
            }
            throw new ShopifyApiException('discountAutomaticBasicCreate: '.$message);
        }

        return $data['discountAutomaticBasicCreate']['automaticDiscountNode']['id'];
    }

    /**
     * Remove the funnel's own per-funnel discounts (the cutover to the shared discounts). Only ids recorded on the
     * funnel are touched.
     */
    public function removeLegacyDiscounts(Funnel $funnel): void
    {
        $this->steps = [];
        $this->deleteDiscounts($funnel);
    }

    protected function deleteDiscounts(Funnel $funnel): void
    {
        $ids = $funnel->discount_ids ?? [];
        foreach ($ids as $id) {
            $data = $this->client->query(<<<'GQL'
                mutation($id: ID!) {
                    discountAutomaticDelete(id: $id) { deletedAutomaticDiscountId userErrors { field message } }
                }
            GQL, ['id' => $id]);

            $errors = $data['discountAutomaticDelete']['userErrors'] ?? [];
            // Already gone (deleted in the Shopify admin) is fine.
            if ($errors && ! collect($errors)->contains(fn ($e) => str_contains(strtolower($e['message'] ?? ''), 'not exist') || str_contains(strtolower($e['message'] ?? ''), 'not found'))) {
                throw new ShopifyApiException('discountAutomaticDelete: '.collect($errors)->pluck('message')->implode('; '));
            }
        }

        if ($ids) {
            $funnel->forceFill(['discount_ids' => []])->saveQuietly();
            $this->step('Removed '.count($ids).' previous discount(s)');
        }
    }

    /**
     * Write every active funnel to the app-owned metafield the storefront reads.
     */
    public function publishConfig(?int $excludeId = null): void
    {
        $funnels = Funnel::with('items')
            ->where('status', Funnel::ACTIVE)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->orderBy('id')
            ->get();

        $config = [
            'v' => 2,
            'currency' => $this->currency(),
            'funnels' => $funnels->map(fn ($f) => $this->storefrontFunnel($f))->values()->all(),
        ];

        $this->client->mutate('metafieldsSet', <<<'GQL'
            mutation($metafields: [MetafieldsSetInput!]!) {
                metafieldsSet(metafields: $metafields) { metafields { id } userErrors { field message } }
            }
        GQL, ['metafields' => [[
            'ownerId' => $this->appInstallationId(),
            'namespace' => self::CONFIG_NAMESPACE,
            'key' => self::CONFIG_KEY,
            'type' => 'json',
            'value' => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]]]);

        $this->step(sprintf(
            'Storefront config published (%d active funnel(s), %d offer product(s))',
            count($config['funnels']),
            array_sum(array_map(fn ($f) => count($f['offer_products']), $config['funnels'])),
        ));
    }

    public function storefrontFunnel(Funnel $f): array
    {
        $trigger = FunnelDefaults::merge('trigger', $f->trigger);
        $placements = FunnelDefaults::merge('placements', $f->placements);
        $settings = FunnelDefaults::merge('settings', $f->settings);

        return [
            'id' => $f->id,
            'name' => $f->name,
            'trigger' => [
                'all' => (bool) $trigger['all'],
                'cart_min' => ($trigger['cart_value']['enabled'] ?? false) ? (float) $trigger['cart_value']['min'] : null,
                'products' => array_values(array_map(fn ($p) => (int) Gid::toId($p['id']), $trigger['products'])),
                'collections' => array_values(array_map(fn ($c) => (int) Gid::toId($c['id']), $trigger['collections'])),
                'tags' => array_values(array_map('strval', $trigger['tags'])),
            ],
            'product_page' => ($placements['product_page']['enabled'] ?? false) ? ($placements['product_page']['style'] ?? 'inpage') : null,
            'cart_page' => (bool) ($placements['cart_page']['enabled'] ?? false),
            'settings' => [
                'hide_oos' => (bool) $settings['hide_out_of_stock'],
                'show_compare' => (bool) $settings['show_compare_price'],
                'hide_once_rejected' => (bool) $settings['hide_once_rejected'],
                'single' => (bool) $settings['allow_single'],
                'after_accept' => $settings['after_accept'],
                'reject' => $settings['reject_behaviour'],
                'delay' => (int) $settings['popup_delay'],
                'starts_at' => $settings['starts_at'],
                'ends_at' => $settings['ends_at'],
                'variant_selection' => $settings['variant_selection'],
            ],
            'design' => FunnelDefaults::merge('design', $f->design),
            't' => FunnelDefaults::merge('translations', $f->translations),
            'items' => $f->items->map(fn ($i) => [
                'product_id' => (int) Gid::toId($i->product_id),
                'variant_id' => (int) Gid::toId($i->variant_id),
                'handle' => $i->handle,
                'title' => $i->product_title,
                'variant' => $i->variant_title !== 'Default Title' ? $i->variant_title : null,
                'image' => $i->image_url,
                'qty' => $i->quantity,
                'max' => $i->max_quantity,
                'type' => $i->discount_type,
                'value' => (float) $i->discount_value,
            ])->values()->all(),
            // One entry per product with its variant choices; one single-variant entry per variant in separate mode.
            'offer_products' => array_map(fn ($p) => [
                'product_id' => (int) Gid::toId($p['product_id']),
                'handle' => $p['default']['handle'],
                'title' => $p['default']['product_title'],
                'image' => $p['default']['image_url'],
                'default_variant_id' => (int) Gid::toId($p['default_variant_id']),
                'variants' => array_map(fn ($i) => [
                    'variant_id' => (int) Gid::toId($i['variant_id']),
                    'variant' => ($i['variant_title'] ?? null) !== 'Default Title' ? $i['variant_title'] : null,
                    'image' => $i['image_url'],
                    'qty' => (int) $i['quantity'],
                    'max' => $i['max_quantity'],
                    'type' => $i['discount_type'],
                    'value' => (float) $i['discount_value'],
                ], $p['items']),
            ], $this->funnels->offerProducts($f->items, $settings['variant_selection'])),
        ];
    }

    protected function appInstallationId(): string
    {
        return Cache::remember('funnels.app_installation.'.md5($this->client->credentials()->shopDomain()), now()->addDay(), function () {
            $data = $this->client->query('{ currentAppInstallation { id } }');

            return $data['currentAppInstallation']['id'] ?? throw new ShopifyApiException('Could not read the app installation.');
        });
    }

    protected function currency(): string
    {
        return Cache::remember('funnels.currency.'.md5($this->client->credentials()->shopDomain()), now()->addDay(), function () {
            return $this->client->query('{ shop { currencyCode } }')['shop']['currencyCode'] ?? 'USD';
        });
    }

    protected function money(float $value): string
    {
        $currency = $this->currency();
        if (class_exists(\NumberFormatter::class)) {
            $formatted = (new \NumberFormatter('en', \NumberFormatter::CURRENCY))->formatCurrency($value, $currency);
            if ($formatted !== false) {
                return $formatted;
            }
        }

        // Without the intl extension: common symbols, otherwise the ISO code.
        $symbols = ['GBP' => '£', 'USD' => '$', 'EUR' => '€', 'INR' => '₹', 'AUD' => 'A$', 'CAD' => 'CA$', 'NZD' => 'NZ$', 'JPY' => '¥'];

        return isset($symbols[$currency])
            ? $symbols[$currency].number_format($value, $currency === 'JPY' ? 0 : 2)
            : $currency.' '.number_format($value, 2);
    }

    // ------------------------------------------------------------------

    protected function run(Funnel $funnel, string $operation, callable $callback, bool $markSynced = true): void
    {
        $this->steps = [];
        $started = microtime(true);

        try {
            $callback();
            if ($markSynced) {
                $funnel->forceFill(['sync_status' => 'synced', 'last_synced_at' => now(), 'last_sync_error' => null])->saveQuietly();
            }
            $this->log($funnel, $operation, 'success', null, $started);
        } catch (Throwable $e) {
            $funnel->forceFill(['sync_status' => 'failed', 'last_sync_error' => $e->getMessage()])->saveQuietly();
            $this->log($funnel, $operation, 'failed', $e->getMessage(), $started);

            throw $e;
        }
    }

    protected function step(string $message): void
    {
        $this->steps[] = $message;
    }

    protected function log(Funnel $funnel, string $operation, string $status, ?string $error, float $started): void
    {
        BundleSyncLog::create([
            'funnel_id' => $funnel->id,
            'operation' => $operation,
            'status' => $status,
            'details' => ['steps' => $this->steps, 'funnel' => $funnel->name],
            'error' => $error,
            'duration_ms' => (int) ((microtime(true) - $started) * 1000),
            'user_id' => auth()->id(),
        ]);
    }
}
