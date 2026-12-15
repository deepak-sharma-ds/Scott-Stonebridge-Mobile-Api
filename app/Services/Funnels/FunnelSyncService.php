<?php

namespace App\Services\Funnels;

use App\Jobs\Funnels\SyncFunnelRulesJob;
use App\Models\Bundles\BundleSyncLog;
use App\Models\Funnels\Funnel;
use App\Models\Funnels\FunnelFeedEntry;
use App\Models\Funnels\FunnelItem;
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
 *     - shared: the funnel's Variant Rules (ADR 0032).
 *     Each bundle line shows a label like "BUNDLE OFFER 10% OFF" in the cart and at checkout.
 *  2. The Storefront Feed (ADR 0033), kept by FeedPublisher: hidden first (before discounts or rules come off),
 *     shown last (after they are written), and hidden when a sync fails.
 */
class FunnelSyncService
{
    public const CONFIG_NAMESPACE = 'zymox_funnels';

    public const FUNCTION_CONFIG_KEY = 'function-config';

    protected array $steps = [];

    public function __construct(
        protected ShopifyAdminClient $client,
        protected FunnelService $funnels,
        protected VariantRuleSync $rules,
        protected SharedDiscountService $sharedDiscounts,
        protected FeedPublisher $feed,
    ) {}

    /**
     * Recreate the funnel's discounts and update the storefront feed. In the shared discount mode (ADR 0032)
     * there is no discount of its own: the funnel's Variant Rules are written instead (see syncRules()).
     */
    public function sync(Funnel $funnel, string $operation = 'sync'): void
    {
        if (FunnelDefaults::sharedDiscountMode()) {
            $this->hideBeforeQueued($funnel, false);
            SyncFunnelRulesJob::dispatch($funnel->id, $operation);

            return;
        }

        $this->run($funnel, $operation, function () use ($funnel) {
            $funnel->loadMissing('items');
            if ($funnel->isActive() && config('bundles.discount_mode', 'function') === 'function') {
                $this->assertFunctionConfigFits($funnel);
            }
            if (! $funnel->isActive()) {
                $this->hideFromFeed($funnel);
            }
            $this->deleteDiscounts($funnel);

            if ($funnel->isActive()) {
                $this->createDiscounts($funnel);
                $this->publishToFeed($funnel);
            }
        });
    }

    /**
     * Remove the funnel's discounts (on delete) and take it out of the storefront feed.
     */
    public function remove(Funnel $funnel): void
    {
        if (FunnelDefaults::sharedDiscountMode()) {
            $this->hideBeforeQueued($funnel, true);
            SyncFunnelRulesJob::dispatch($funnel->id, 'delete');

            return;
        }

        $this->run($funnel, 'delete', function () use ($funnel) {
            $this->hideFromFeed($funnel);
            $this->deleteDiscounts($funnel);
        }, markSynced: false);
    }

    /**
     * Shared discount mode: write the funnel's Variant Rules to its variants and update the storefront feed.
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
                    // Hide first: a paused or deleted funnel leaves the storefront before its rules come off.
                    if ($deleting || ! $funnel->isActive()) {
                        $this->hideFromFeed($funnel);
                    }

                    // The class's discount comes first: a funnel never has rules for a class that has no discount.
                    if (! $deleting && $funnel->isActive() && $funnel->items->contains(fn ($i) => $i->discount_type !== FunnelItem::NONE)) {
                        $combineClass = VariantRuleBuilder::combineClass(FunnelDefaults::merge('settings', $funnel->settings));
                        $this->sharedDiscounts->ensure($combineClass);
                        $this->step('Shared bundle discount ready: '.SharedDiscountService::title($combineClass));
                    }

                    $this->rules->write($funnel, $deleting, $this->moneyFormatter(), fn (string $message) => $this->step($message));

                    // Show last, and only when every write succeeded: the widget must not offer a discount that is not ready.
                    if (! $deleting && $funnel->isActive()) {
                        $this->publishToFeed($funnel);
                    }
                }, markSynced: ! $deleting);
            });
        } catch (LockTimeoutException) {
            // The hide inside the sync never ran: keep a paused or deleted funnel off the storefront anyway.
            if ($deleting || ! $funnel->isActive()) {
                $this->failClosed($funnel);
            }

            throw new ShopifyApiException('Another funnel is syncing to Shopify. Try again in a moment.');
        }
    }

    /**
     * Hide first, also when the rules are written later by a queue worker: a paused, deleted or not yet live funnel
     * leaves the storefront now, not when the worker gets to it. With the `sync` connection the job runs at once and
     * does this itself. Best effort: the job and the drift check repair a failure.
     */
    protected function hideBeforeQueued(Funnel $funnel, bool $deleting): void
    {
        if (config('bundles.funnel.rule_sync_connection', 'sync') === 'sync') {
            return;
        }

        try {
            if ($deleting || ! $this->feed->isPublishable($funnel)) {
                $this->feed->unpublish($funnel);
                $this->feed->touch();
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A sync that gave up (the queue ran out of retries): the funnel is marked failed and kept off the storefront,
     * because its rules may be half written or still on its variants.
     */
    public function markFailed(int $funnelId, Throwable $e): void
    {
        $funnel = Funnel::withTrashed()->find($funnelId);
        // A failure inside the sync already marked it and hid it; this is for one that never got that far.
        if (! $funnel || $funnel->sync_status === 'failed') {
            return;
        }

        $funnel->forceFill(['sync_status' => 'failed', 'last_sync_error' => $e->getMessage()])->saveQuietly();
        $this->failClosed($funnel);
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
     * Show the funnel on the storefront: publish its entry and tell the storefront the feed changed. A funnel that
     * does not belong in the feed (no offer items) is hidden instead.
     */
    protected function publishToFeed(Funnel $funnel): void
    {
        if ($this->feed->isPublishable($funnel)) {
            $this->feed->publish($funnel);
            $this->feed->touch();
            $this->step('Storefront feed: funnel published');

            return;
        }

        $this->hideFromFeed($funnel);
    }

    /**
     * Take the funnel off the storefront and tell the storefront the feed changed.
     */
    protected function hideFromFeed(Funnel $funnel): void
    {
        $this->feed->unpublish($funnel);
        $this->feed->touch();
        $this->step('Storefront feed: funnel hidden');
    }

    protected function money(float $value): string
    {
        $currency = $this->feed->currency();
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
            $this->failClosed($funnel);
            $this->log($funnel, $operation, 'failed', $e->getMessage(), $started);

            throw $e;
        }
    }

    /**
     * A failed sync may have left the funnel's discount or rules half written, so it must not be offered: its entry
     * is removed from the feed. The feed version is told best-effort (Shopify may be what failed); the funnel's
     * retry publishes it again.
     */
    /**
     * A change that does not need a Shopify sync (a rename) still shows on the storefront: if the funnel is in the feed,
     * its entry is rebuilt and the feed version told. Never fails the caller; the hourly drift check repairs it.
     */
    public function refreshFeedEntry(Funnel $funnel): void
    {
        try {
            if (FunnelFeedEntry::query()->where('funnel_id', $funnel->id)->exists() && $this->feed->isPublishable($funnel)) {
                $this->feed->publish($funnel->fresh('items'));
                $this->feed->touch();
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function failClosed(Funnel $funnel): void
    {
        try {
            $this->feed->unpublish($funnel);
            $this->feed->touch();
        } catch (Throwable) {
            // The entry is already gone from the database; the original error is what the caller reports.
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
