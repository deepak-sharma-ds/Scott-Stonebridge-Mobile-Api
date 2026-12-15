<?php

namespace App\Services\Funnels;

use Illuminate\Support\Facades\Log;
use stdClass;
use Throwable;

/**
 * Builds the Storefront Feed answer for a Page Context (ADR 0033): the matching funnels, the live stock of their
 * variants, the feed version and the shop currency. Shared by the storefront proxy and the mobile API. Fails closed:
 * an internal error answers an empty feed, so a broken feed never breaks a page or a cart.
 */
class FeedResponder
{
    public function __construct(
        protected FeedMatcher $matcher,
        protected FeedPublisher $feed,
        protected FeedStock $stock,
    ) {}

    /**
     * @param  array<string, mixed>  $context  validated Page Context: type, product, cart, cart_funnels
     * @return array{format: int, version: string, currency: string|null, funnels: array<int, array<string, mixed>>, stock: array<int|string, mixed>|stdClass}
     */
    public function build(array $context): array
    {
        try {
            $entries = $this->matcher->match($context);

            $variantIds = $entries->flatMap(fn ($entry) => array_column((array) ($entry->payload['items'] ?? []), 'variant_id'))->all();
            $levels = $this->stock->forVariants($variantIds);

            if ($entries->count() > (int) config('bundles.feed.warn_matches', 25)) {
                Log::warning('Storefront feed: many funnels match one page.', ['count' => $entries->count(), 'type' => $context['type'] ?? null]);
            }

            return [
                'format' => 2,
                'version' => $this->feed->version(),
                'currency' => $this->feed->currency(),
                'funnels' => $entries->pluck('payload')->values()->all(),
                'stock' => $levels === [] ? new stdClass : $levels,
            ];
        } catch (Throwable $e) {
            report($e);

            return self::empty();
        }
    }

    /**
     * @return array{format: int, version: string, currency: null, funnels: array<int, never>, stock: stdClass}
     */
    public static function empty(): array
    {
        return ['format' => 2, 'version' => '', 'currency' => null, 'funnels' => [], 'stock' => new stdClass];
    }
}
