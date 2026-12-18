<?php

namespace App\Http\Controllers\Api\V1;

use App\Contracts\Services\CartServiceInterface;
use App\Exceptions\ShopifyNotFoundException;
use App\Http\Controllers\Base\BaseApiController;
use App\Http\Requests\BundleOffers\BundleOfferEventsRequest;
use App\Http\Requests\BundleOffers\BundleOffersRequest;
use App\Services\Funnels\BuyerCurrencyResolver;
use App\Services\Funnels\FeedResponder;
use App\Services\Funnels\FunnelTrackingService;
use App\Services\Funnels\OfferContextResolver;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * Bundle funnels for the mobile app (ADR 0033, Storefront Feed). The storefront widget gets its funnels through the
 * Shopify app proxy, which only the storefront can call; this is the same feed for the app. The discount itself is
 * applied by Shopify at checkout to cart lines that carry the `_zb_funnel` attribute.
 */
class BundleOfferController extends BaseApiController
{
    /** The line attribute that names the funnel a cart line was added for (read by the discount and the order webhook). */
    protected const FUNNEL_ATTRIBUTE = '_zb_funnel';

    public function __construct(
        protected FeedResponder $responder,
        protected OfferContextResolver $contexts,
        protected CartServiceInterface $cartService,
        protected BuyerCurrencyResolver $currencies,
    ) {}

    /**
     * The funnels that apply to a product page or to the cart, with live stock. Fails closed: when the backend cannot
     * work out the page, the answer is an empty feed (status 200), so offers never block the product page or cart.
     */
    public function offers(BundleOffersRequest $request): JsonResponse
    {
        try {
            $context = $request->input('type') === 'product'
                ? $this->productContext((string) $request->input('product_id'))
                : $this->cartContext((string) $request->input('cart_id'));
        } catch (ShopifyNotFoundException $e) {
            return $this->notFound($e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return $this->success('Bundle offers fetched', FeedResponder::empty());
        }

        $feed = $context === null ? FeedResponder::empty() : $this->responder->build($context);

        return $this->success('Bundle offers fetched', $feed + ['buyer' => $this->buyer($request, $feed)]);
    }

    /**
     * Record funnel events (impression, accept, reject, checkout).
     */
    public function events(BundleOfferEventsRequest $request, FunnelTrackingService $tracking): JsonResponse
    {
        return $this->success('Events recorded', ['recorded' => $tracking->recordEvents($request->validated('events'))]);
    }

    /**
     * The currency the buyer is shown and the rate from the shop currency to it (the feed's fixed discounts and cart
     * value conditions are in the shop currency). The buyer's currency is the one the app sends in `X-Currency`, as on
     * the cart calls. The rate is null when it could not be worked out; the cart's own amounts stay the authority.
     *
     * @param  array<string, mixed>  $feed
     * @return array{currency: string, rate: float|null}
     */
    protected function buyer(BundleOffersRequest $request, array $feed): array
    {
        $requested = (string) ($request->attributes->get('currency') ?: config('shopify.currency', 'GBP'));
        $shop = $feed['currency'] ?? null;

        if ($shop === null || $feed['funnels'] === []) {
            return ['currency' => $requested, 'rate' => null];
        }

        $variantIds = collect($feed['funnels'])->flatMap(fn ($funnel) => array_column((array) ($funnel['items'] ?? []), 'variant_id'))->all();

        return $this->currencies->resolve((string) $shop, $requested, $variantIds);
    }

    /**
     * @return array<string, mixed>|null the Page Context, or null when Shopify does not know the product
     */
    protected function productContext(string $productId): ?array
    {
        $product = collect($this->contexts->resolve([$productId]))->first();

        return $product === null ? null : ['type' => 'product', 'product' => $product];
    }

    /**
     * @return array<string, mixed> the Page Context of the cart: its products, and the funnels its lines were added for
     *
     * @throws ShopifyNotFoundException when the cart does not exist
     */
    protected function cartContext(string $cartId): array
    {
        $cart = $this->cartService->getCart($cartId);

        $products = $this->contexts->resolve(array_map(fn ($line) => $line->productId, $cart->lineItems));
        $funnels = [];
        $items = [];
        foreach ($cart->lineItems as $line) {
            $product = $products[OfferContextResolver::numericId($line->productId)] ?? null;
            if ($product !== null) {
                $items[] = $product;
            }
            foreach ($line->attributes as $attribute) {
                if (($attribute['key'] ?? null) === self::FUNNEL_ATTRIBUTE && (int) ($attribute['value'] ?? 0) > 0) {
                    $funnels[] = (int) $attribute['value'];
                }
            }
        }

        return [
            'type' => 'cart',
            'cart' => ['items' => $items],
            'cart_funnels' => array_slice(array_values(array_unique($funnels)), 0, 100),
        ];
    }
}
