<?php

namespace App\Services\Funnels;

use App\Services\Bundles\BundleCatalogService;
use App\Services\Bundles\ShopifyBundleCredentials;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Live stock of the variants in a feed response (ADR 0033). Read from Shopify and kept per variant for 60 seconds;
 * the same answer the theme embed printed: only variants Shopify tracks are listed, as [quantity, continueSelling].
 *
 * Never fails the feed: when Shopify is slow, throttled or refuses, the older value is served and anything unknown is
 * left out, which the widget reads as "can buy".
 */
class FeedStock
{
    /** Seconds a variant's stock is trusted. */
    public const FRESH_SECONDS = 60;

    /** Seconds an older value is kept to serve while Shopify is failing. */
    protected const STALE_SECONDS = 86400;

    public function __construct(
        protected BundleCatalogService $catalog,
        protected ShopifyBundleCredentials $credentials,
    ) {}

    /**
     * @param  array<int, int|string>  $variantIds  numeric variant ids
     * @return array<string, array{0: int, 1: int}> variant id => [quantity, continue selling 0|1], tracked variants only
     */
    public function forVariants(array $variantIds): array
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($variantIds))));
        if ($ids === []) {
            return [];
        }

        $fresh = $this->read($ids, 'fresh');
        $missing = array_values(array_diff($ids, array_keys($fresh)));

        if ($missing !== []) {
            $fresh += $this->refresh($missing);
        }

        $stock = [];
        foreach ($ids as $id) {
            $entry = $fresh[$id] ?? null;
            if (is_array($entry) && ($entry['t'] ?? false)) {
                $stock[(string) $id] = [(int) $entry['q'], (int) $entry['c']];
            }
        }

        return $stock;
    }

    /**
     * Fetch the cold variants in one batch, under a lock so a cold cache hit by many shoppers makes one call. A request
     * that does not get the lock serves the older values it has instead of waiting.
     *
     * @param  array<int, int>  $missing
     * @return array<int, array{t: bool, q: int, c: int}> what to serve for the variants (fresh, or older when unavailable)
     */
    protected function refresh(array $missing): array
    {
        sort($missing);
        $lock = Cache::lock($this->key('lock', md5(implode(',', $missing))), 15);

        if (! $lock->get()) {
            return $this->read($missing, 'stale');
        }

        try {
            // Another request may have filled the cache while this one was getting the lock.
            $served = $this->read($missing, 'fresh');
            $missing = array_values(array_diff($missing, array_keys($served)));
            if ($missing === []) {
                return $served;
            }

            try {
                $found = $this->catalog->fetchVariants(array_map(fn (int $id) => "gid://shopify/ProductVariant/{$id}", $missing));
            } catch (Throwable $e) {
                $this->logFailure($e);

                return $served + $this->read($missing, 'stale');
            }

            foreach ($missing as $id) {
                $variant = $found["gid://shopify/ProductVariant/{$id}"] ?? null;
                // A variant Shopify no longer returns is remembered as untracked, so it is not asked for again each request.
                $entry = [
                    't' => (bool) ($variant['inventory_tracked'] ?? false),
                    'q' => (int) ($variant['inventory_quantity'] ?? 0),
                    'c' => ($variant['continue_selling'] ?? false) ? 1 : 0,
                ];
                Cache::put($this->key('fresh', $id), $entry, self::FRESH_SECONDS);
                Cache::put($this->key('stale', $id), $entry, self::STALE_SECONDS);
                $served[$id] = $entry;
            }

            return $served;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, array{t: bool, q: int, c: int}> only the variants that have a value
     */
    protected function read(array $ids, string $kind): array
    {
        $keys = [];
        foreach ($ids as $id) {
            $keys[$this->key($kind, $id)] = $id;
        }

        $found = [];
        foreach (Cache::many(array_keys($keys)) as $key => $value) {
            if (is_array($value)) {
                $found[$keys[$key]] = $value;
            }
        }

        return $found;
    }

    protected function key(string $kind, int|string $id): string
    {
        return 'funnels.stock.'.$kind.'.'.md5($this->credentials->shopDomain()).'.'.$id;
    }

    /** One log line per minute, however many requests fail. */
    protected function logFailure(Throwable $e): void
    {
        if (Cache::add($this->key('failure-log', 0), 1, 60)) {
            Log::warning('Storefront feed: stock could not be read from Shopify; serving older values.', ['error' => $e->getMessage()]);
        }
    }
}
