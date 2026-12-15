<?php

namespace App\Services\Funnels;

use App\Models\Funnels\FunnelFeedEntry;
use App\Models\Funnels\FunnelFeedTrigger;
use App\Services\Bundles\ShopifyBundleCredentials;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Picks the Storefront Feed entries that can apply to a page (ADR 0033). It returns a superset: the widget's own
 * matching and schedule checks stay the final judge. One query however many funnels are published.
 *
 * - product page: entries with a product-page placement that apply to every product, or to the page's product,
 *   one of its collections or one of its tags (compared lower-cased);
 * - cart page: entries with a cart-page placement that apply to every product, have a cart value condition (the
 *   widget applies the currency rate), or match any cart item's product, collection or tag;
 * - always: the published entries named in `cart_funnels`, whatever their trigger and dates (the cart guard needs
 *   their definitions; the widget does not offer one that is outside its window).
 * Page matches are inside their schedule window at `$at`.
 */
class FeedMatcher
{
    public function __construct(protected ShopifyBundleCredentials $credentials) {}

    /**
     * @param  array<string, mixed>  $context  validated Page Context: type, product, cart, cart_funnels
     * @return Collection<int, FunnelFeedEntry> ordered by funnel id
     */
    public function match(array $context, ?Carbon $at = null): Collection
    {
        $at ??= now();
        $type = (string) ($context['type'] ?? '');
        $named = array_values(array_unique(array_map('intval', (array) ($context['cart_funnels'] ?? []))));

        $page = match ($type) {
            'product' => $this->productPage($context['product'] ?? []),
            'cart' => $this->cartPage((array) ($context['cart']['items'] ?? [])),
            default => null,
        };

        if ($page === null && $named === []) {
            return new Collection;
        }

        return FunnelFeedEntry::query()
            ->where('shop_domain', $this->credentials->shopDomain())
            ->where(function (Builder $query) use ($page, $named, $at) {
                if ($page !== null) {
                    $query->where(fn (Builder $q) => $this->applyPage($q, $page, $at));
                }
                if ($named !== []) {
                    // Named by the cart, so an ended offer is still described; one that has not started is not revealed.
                    $query->orWhere(fn (Builder $q) => $q->whereIn('funnel_id', $named)
                        ->where(fn (Builder $w) => $w->whereNull('live_from')->orWhere('live_from', '<=', $at)));
                }
            })
            ->orderBy('funnel_id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $product
     * @return array{placement: string, products: array<int, string>, collections: array<int, string>, tags: array<int, string>}
     */
    protected function productPage(array $product): array
    {
        return $this->page('product_page', [$product]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array{placement: string, products: array<int, string>, collections: array<int, string>, tags: array<int, string>}|null
     */
    protected function cartPage(array $items): ?array
    {
        // An empty cart has no cart page offer.
        return $items === [] ? null : $this->page('cart_page', $items);
    }

    /**
     * @param  array<int, array<string, mixed>>  $products  each with id, collections, tags
     * @return array{placement: string, products: array<int, string>, collections: array<int, string>, tags: array<int, string>}
     */
    protected function page(string $placement, array $products): array
    {
        $ids = [];
        $collections = [];
        $tags = [];
        foreach ($products as $product) {
            if (isset($product['id'])) {
                $ids[] = (string) $product['id'];
            }
            foreach ((array) ($product['collections'] ?? []) as $collection) {
                $collections[] = (string) $collection;
            }
            foreach ((array) ($product['tags'] ?? []) as $tag) {
                $tags[] = FunnelFeedTrigger::tagValue((string) $tag);
            }
        }

        return [
            'placement' => $placement,
            'products' => array_values(array_unique($ids)),
            'collections' => array_values(array_unique($collections)),
            'tags' => array_values(array_unique($tags)),
        ];
    }

    /**
     * @param  Builder<FunnelFeedEntry>  $query
     * @param  array{placement: string, products: array<int, string>, collections: array<int, string>, tags: array<int, string>}  $page
     */
    protected function applyPage(Builder $query, array $page, Carbon $at): void
    {
        $query->where($page['placement'], true)
            ->where(fn (Builder $q) => $q->whereNull('live_from')->orWhere('live_from', '<=', $at))
            ->where(fn (Builder $q) => $q->whereNull('live_until')->orWhere('live_until', '>=', $at))
            ->where(function (Builder $q) use ($page) {
                $q->where('trigger_all', true);

                if ($page['placement'] === 'cart_page') {
                    $q->orWhere('has_cart_value', true);
                }

                $kinds = array_filter([
                    FunnelFeedTrigger::PRODUCT => $page['products'],
                    FunnelFeedTrigger::COLLECTION => $page['collections'],
                    FunnelFeedTrigger::TAG => $page['tags'],
                ]);
                if ($kinds !== []) {
                    // One nested group: the relation adds its own key constraint, and a bare OR would escape it.
                    $q->orWhereHas('triggers', fn (Builder $t) => $t->where(function (Builder $any) use ($kinds) {
                        foreach ($kinds as $kind => $values) {
                            $any->orWhere(fn (Builder $m) => $m->where('kind', $kind)->whereIn('value', $values));
                        }
                    }));
                }
            });
    }
}
