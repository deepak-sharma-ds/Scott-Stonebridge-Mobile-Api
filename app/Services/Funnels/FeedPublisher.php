<?php

namespace App\Services\Funnels;

use App\Models\Funnels\Funnel;
use App\Models\Funnels\FunnelFeedEntry;
use App\Models\Funnels\FunnelFeedTrigger;
use App\Services\Bundles\Gid;
use App\Services\Bundles\ShopifyAdminClient;
use App\Services\Bundles\ShopifyApiException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the Storefront Feed (ADR 0033): one entry per published funnel, with its indexed triggers. Publishing and
 * unpublishing only touch the database; `touch()` tells the storefront something changed by writing the feed
 * version to a small app metafield.
 *
 * The caller decides when a funnel is shown (FunnelSyncService): hide first (unpublish before the rules come off),
 * show last (publish after the rules are written), and hide on any failed sync, so the storefront never offers a
 * discount whose rules may be inconsistent.
 */
class FeedPublisher
{
    /** The app metafield the theme embed reads: {"v": version, "n": published funnel count}. */
    public const METAFIELD_KEY = 'feed';

    /** The metafield the storefront read before the feed (all funnels in one value); removed by the cutover. */
    public const LEGACY_METAFIELD_KEY = 'config';

    public function __construct(protected ShopifyAdminClient $client, protected FunnelService $funnels) {}

    /**
     * Whether the funnel belongs in the feed once synced: it is active, has offer items and, in the shared discount
     * mode, is inside its schedule window. In that mode a funnel's discount rules are on the variants only while it
     * is live (ADR 0032), so the offer is shown only while they are; the window sync (`funnels:sync-windows`) opens
     * and closes both together. A funnel with no discounted line is shown as before; it just has no rules.
     */
    public function isPublishable(Funnel $funnel): bool
    {
        $funnel->loadMissing('items');

        if (! $funnel->isActive() || $funnel->items->isEmpty()) {
            return false;
        }

        if (! FunnelDefaults::sharedDiscountMode()) {
            return true;
        }

        $settings = FunnelDefaults::merge('settings', (array) $funnel->settings);

        return ($settings['starts_at'] === null || now()->gte(Carbon::parse($settings['starts_at'])))
            && ($settings['ends_at'] === null || now()->lte(Carbon::parse($settings['ends_at'])));
    }

    /**
     * Create or replace the funnel's entry and triggers from its stored state, in one transaction.
     */
    public function publish(Funnel $funnel): void
    {
        $attributes = $this->entryAttributes($funnel);
        $rows = $this->triggerRows($funnel);

        DB::transaction(function () use ($funnel, $attributes, $rows) {
            FunnelFeedEntry::query()->updateOrCreate(['funnel_id' => $funnel->id], $attributes);

            FunnelFeedTrigger::query()->where('funnel_id', $funnel->id)->delete();
            if ($rows) {
                FunnelFeedTrigger::query()->insert($rows);
            }
        });
    }

    /**
     * @return array<string, mixed> the entry's columns for the funnel as it is now
     */
    protected function entryAttributes(Funnel $funnel): array
    {
        $funnel->loadMissing('items');
        $settings = FunnelDefaults::merge('settings', (array) $funnel->settings);
        $trigger = FunnelDefaults::merge('trigger', (array) $funnel->trigger);
        $placements = FunnelDefaults::merge('placements', (array) $funnel->placements);

        return [
            'shop_domain' => $funnel->shop_domain,
            'payload' => $this->storefrontFunnel($funnel),
            'live_from' => $this->time($settings['starts_at']),
            'live_until' => $this->time($settings['ends_at']),
            'trigger_all' => (bool) $trigger['all'],
            'has_cart_value' => (bool) ($trigger['cart_value']['enabled'] ?? false) && (float) ($trigger['cart_value']['min'] ?? 0) > 0,
            'product_page' => (bool) ($placements['product_page']['enabled'] ?? false),
            'cart_page' => (bool) ($placements['cart_page']['enabled'] ?? false),
        ];
    }

    /**
     * @return array<int, array{funnel_id: int, kind: string, value: string}> the funnel's distinct trigger rows
     */
    protected function triggerRows(Funnel $funnel): array
    {
        $trigger = FunnelDefaults::merge('trigger', (array) $funnel->trigger);

        $triggers = array_merge(
            array_map(fn ($p) => [FunnelFeedTrigger::PRODUCT, (string) Gid::toId($p['id'])], $trigger['products']),
            array_map(fn ($c) => [FunnelFeedTrigger::COLLECTION, (string) Gid::toId($c['id'])], $trigger['collections']),
            array_map(fn ($t) => [FunnelFeedTrigger::TAG, FunnelFeedTrigger::tagValue((string) $t)], $trigger['tags']),
        );

        return collect($triggers)
            ->unique(fn ($t) => $t[0].'|'.$t[1])
            ->map(fn ($t) => ['funnel_id' => $funnel->id, 'kind' => $t[0], 'value' => $t[1]])
            ->sortBy(fn ($r) => $r['kind'].'|'.$r['value'])
            ->values()
            ->all();
    }

    /**
     * Remove the funnel's entry and triggers (a no-op when it has none).
     */
    public function unpublish(Funnel|int $funnel): void
    {
        $id = $funnel instanceof Funnel ? $funnel->id : $funnel;

        DB::transaction(function () use ($id) {
            FunnelFeedEntry::query()->where('funnel_id', $id)->delete();
            FunnelFeedTrigger::query()->where('funnel_id', $id)->delete();
        });
    }

    /**
     * Rebuild the payload of every funnel that already has an entry (a design change, for example), and drop the
     * entry of a funnel that no longer belongs. Funnels without an entry are not published here: only a successful
     * sync does that. Writes the feed version once if anything was refreshed.
     *
     * @return int how many entries were refreshed
     */
    public function refreshAll(?string $shop = null): int
    {
        return $this->withShopLock(fn () => $this->refreshAllLocked($shop));
    }

    protected function refreshAllLocked(?string $shop): int
    {
        $refreshed = 0;

        FunnelFeedEntry::query()
            ->when($shop, fn ($query) => $query->where('shop_domain', $shop))
            ->orderBy('id')
            ->chunkById(100, function ($entries) use (&$refreshed) {
                foreach ($entries as $entry) {
                    $funnel = Funnel::query()->with('items')->find($entry->funnel_id);

                    if ($funnel && $this->isPublishable($funnel) && $funnel->sync_status === 'pending') {
                        // Mid-sync: its own sync publishes the new version.
                        continue;
                    }

                    if ($funnel && $this->isPublishable($funnel)) {
                        $this->publish($funnel);
                    } else {
                        $this->unpublish($entry->funnel_id);
                    }
                    $refreshed++;
                }
            });

        if ($refreshed > 0) {
            $this->touch();
        }

        return $refreshed;
    }

    /**
     * Compare the feed with the database and, with `$apply`, repair it: publish missing or stale entries and remove
     * entries that should not exist. Writes the version metafield once if anything changed.
     *
     * A funnel belongs in the feed when it is publishable and its last sync succeeded. An active funnel whose sync did
     * not succeed is never published here (its rules may be missing); it is reported in `unsynced`.
     *
     * @return array{missing: array<int, int>, stale: array<int, int>, extra: array<int, int>, unsynced: array<int, int>, changed: bool}
     */
    public function reconcile(string $shop, bool $apply): array
    {
        // One at a time with the funnel syncs of the shop, so a repair never races a save, pause or resume.
        return $this->withShopLock(fn () => $this->reconcileLocked($shop, $apply));
    }

    /**
     * Run a feed change under the same lock the funnel syncs use (a short wait; a held lock fails the call, and the
     * next check repairs).
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function withShopLock(callable $work): mixed
    {
        $name = 'funnels:rules:'.md5($this->client->credentials()->shopDomain());

        return Cache::lock($name, 300)->block(max(0, (int) config('bundles.funnel.rule_sync_lock_wait', 60)), $work);
    }

    /**
     * @return array{missing: array<int, int>, stale: array<int, int>, extra: array<int, int>, unsynced: array<int, int>, changed: bool}
     */
    protected function reconcileLocked(string $shop, bool $apply): array
    {
        $funnels = Funnel::query()->with('items')->where('shop_domain', $shop)->orderBy('id')->get()->keyBy('id');
        $entries = FunnelFeedEntry::query()->where('shop_domain', $shop)->get()->keyBy('funnel_id');

        $missing = $stale = $unsynced = $inFlight = [];
        $expected = [];
        foreach ($funnels as $id => $funnel) {
            if (! $this->isPublishable($funnel)) {
                continue;
            }
            if ($funnel->sync_status === 'pending') {
                // Mid-sync (an edit or a resume): the sync decides, so this check leaves its entry as it is.
                $inFlight[] = $id;

                continue;
            }
            if ($funnel->sync_status !== 'synced') {
                $unsynced[] = $id;

                continue;
            }
            $expected[$id] = $funnel;

            $entry = $entries->get($id);
            if ($entry === null) {
                $missing[] = $id;
            } elseif (! $this->isCurrent($entry, $funnel)) {
                $stale[] = $id;
            }
        }
        $extra = array_values(array_diff($entries->keys()->all(), array_keys($expected), $inFlight));

        $changed = $missing !== [] || $stale !== [] || $extra !== [];
        if ($apply && $changed) {
            foreach ($extra as $id) {
                $this->unpublish($id);
            }
            foreach (array_merge($missing, $stale) as $id) {
                $this->publish($expected[$id]);
            }
            $this->touch();
        }

        return compact('missing', 'stale', 'extra', 'unsynced', 'changed');
    }

    /**
     * Whether the entry still says what the funnel says now: its columns and its trigger rows.
     */
    protected function isCurrent(FunnelFeedEntry $entry, Funnel $funnel): bool
    {
        $wanted = $this->entryAttributes($funnel);

        foreach (['shop_domain', 'trigger_all', 'has_cart_value', 'product_page', 'cart_page'] as $column) {
            if ($entry->{$column} !== $wanted[$column]) {
                return false;
            }
        }
        foreach (['live_from', 'live_until'] as $column) {
            if ($entry->{$column}?->getTimestamp() !== $wanted[$column]?->getTimestamp()) {
                return false;
            }
        }
        if (json_encode($this->normalised($entry->payload)) !== json_encode($this->normalised($wanted['payload']))) {
            return false;
        }

        $have = FunnelFeedTrigger::query()->where('funnel_id', $funnel->id)->orderBy('kind')->orderBy('value')->get(['funnel_id', 'kind', 'value'])->map->toArray()->all();

        return $have === $this->triggerRows($funnel);
    }

    /**
     * Object keys sorted at every level: a JSON column does not keep the order the keys were written in (MySQL
     * sorts them), so two equal payloads are compared in one order. Lists keep their order.
     */
    protected function normalised(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(fn ($v) => $this->normalised($v), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * Whether the old single-value storefront config metafield is still on the shop.
     */
    public function legacyConfigExists(): bool
    {
        $data = $this->client->query('query($ns: String!, $key: String!) { currentAppInstallation { metafield(namespace: $ns, key: $key) { id } } }', [
            'ns' => FunnelSyncService::CONFIG_NAMESPACE, 'key' => self::LEGACY_METAFIELD_KEY,
        ]);

        return ! empty($data['currentAppInstallation']['metafield']['id']);
    }

    /**
     * Remove the old storefront config metafield. Safe to repeat.
     *
     * @return bool whether it was there
     */
    public function removeLegacyConfig(): bool
    {
        if (! $this->legacyConfigExists()) {
            return false;
        }

        $this->client->mutate('metafieldsDelete', <<<'GQL'
            mutation($metafields: [MetafieldIdentifierInput!]!) {
                metafieldsDelete(metafields: $metafields) { deletedMetafields { key } userErrors { field message } }
            }
        GQL, ['metafields' => [[
            'ownerId' => $this->appInstallationId(),
            'namespace' => FunnelSyncService::CONFIG_NAMESPACE,
            'key' => self::LEGACY_METAFIELD_KEY,
        ]]]);

        return true;
    }

    /**
     * Write the feed version metafield, so the storefront knows its saved answers are out of date.
     *
     * @throws ShopifyApiException when Shopify refuses the write
     */
    public function touch(): void
    {
        $shop = $this->client->credentials()->shopDomain();
        $version = (string) (int) (microtime(true) * 1000);
        $count = FunnelFeedEntry::query()->where('shop_domain', $shop)->count();

        $this->client->mutate('metafieldsSet', <<<'GQL'
            mutation($metafields: [MetafieldsSetInput!]!) {
                metafieldsSet(metafields: $metafields) { metafields { id } userErrors { field message } }
            }
        GQL, ['metafields' => [[
            'ownerId' => $this->appInstallationId(),
            'namespace' => FunnelSyncService::CONFIG_NAMESPACE,
            'key' => self::METAFIELD_KEY,
            'type' => 'json',
            'value' => json_encode(['v' => $version, 'n' => $count]),
        ]]]);

        Cache::forever($this->versionCacheKey($shop), $version);
    }

    /**
     * The current feed version: the one last written, or a new one when none is known (a cleared cache).
     */
    public function version(): string
    {
        $key = $this->versionCacheKey($this->client->credentials()->shopDomain());

        return Cache::rememberForever($key, fn () => (string) (int) (microtime(true) * 1000));
    }

    /**
     * A funnel as the storefront widget reads it.
     *
     * @return array<string, mixed>
     */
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
            // An inpage offer that also opens a popup when the shopper clicks Add To Cart without taking the bundle.
            'popup_on_add' => ($placements['product_page']['enabled'] ?? false)
                && ($placements['product_page']['style'] ?? 'inpage') === 'inpage'
                && (bool) ($placements['product_page']['popup_on_add_to_cart'] ?? false),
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

    /**
     * The shop's currency code (cached for a day).
     */
    public function currency(): string
    {
        return Cache::remember('funnels.currency.'.md5($this->client->credentials()->shopDomain()), now()->addDay(), function () {
            return $this->client->query('{ shop { currencyCode } }')['shop']['currencyCode'] ?? 'USD';
        });
    }

    protected function appInstallationId(): string
    {
        return Cache::remember('funnels.app_installation.'.md5($this->client->credentials()->shopDomain()), now()->addDay(), function () {
            $data = $this->client->query('{ currentAppInstallation { id } }');

            return $data['currentAppInstallation']['id'] ?? throw new ShopifyApiException('Could not read the app installation.');
        });
    }

    protected function versionCacheKey(string $shop): string
    {
        return 'funnels.feed.version.'.md5($shop);
    }

    /**
     * A schedule date (stored as ISO 8601) in the application's time zone, the one `now()` and the database use.
     */
    protected function time(?string $value): ?Carbon
    {
        return $value ? Carbon::parse($value)->setTimezone(config('app.timezone')) : null;
    }
}
