<?php

namespace App\Http\Controllers\ShopifyApp;

use App\Http\Controllers\Controller;
use App\Http\Requests\ShopifyApp\FunnelFeedRequest;
use App\Services\Funnels\FeedMatcher;
use App\Services\Funnels\FeedPublisher;
use App\Services\Funnels\FeedStock;
use App\Services\Funnels\FunnelTrackingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use stdClass;
use Throwable;

/**
 * Storefront → app proxy (/apps/Scott-bundles/*). Signature checked by VerifyAppProxySignature.
 */
class ProxyController extends Controller
{
    /**
     * Funnel events from the widget. Body (JSON, also sent as text/plain by sendBeacon):
     * {"events": [{"funnel_id": 1, "type": "impression|accept|reject|checkout"}]}
     */
    public function events(Request $request, FunnelTrackingService $tracking): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        $events = array_slice((array) ($body['events'] ?? []), 0, 50);

        return response()->json(['recorded' => $tracking->recordEvents($events)]);
    }

    /**
     * The funnels that can apply to a page (ADR 0033, Storefront Feed). Body: the Page Context. Fails closed: an
     * internal error answers an empty feed (status 200), so a broken feed never breaks the storefront page.
     */
    public function funnels(FunnelFeedRequest $request, FeedMatcher $matcher, FeedPublisher $feed, FeedStock $stock): Response
    {
        try {
            $entries = $matcher->match($request->validated());

            $variantIds = $entries->flatMap(fn ($entry) => array_column((array) ($entry->payload['items'] ?? []), 'variant_id'))->all();
            $levels = $stock->forVariants($variantIds);

            $body = [
                'format' => 2,
                'version' => $feed->version(),
                'currency' => $feed->currency(),
                'funnels' => $entries->pluck('payload')->values()->all(),
                'stock' => $levels === [] ? new stdClass : $levels,
            ];

            if ($entries->count() > (int) config('bundles.feed.warn_matches', 25)) {
                Log::warning('Storefront feed: many funnels match one page.', ['count' => $entries->count(), 'type' => $request->input('type')]);
            }
        } catch (Throwable $e) {
            report($e);

            $body = ['format' => 2, 'version' => '', 'currency' => null, 'funnels' => [], 'stock' => new stdClass];
        }

        $json = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > (int) config('bundles.feed.warn_bytes', 200000)) {
            Log::info('Storefront feed: a large response.', ['bytes' => strlen($json), 'funnels' => count($body['funnels'])]);
        }

        return response($json, 200, ['Content-Type' => 'application/json']);
    }
}
