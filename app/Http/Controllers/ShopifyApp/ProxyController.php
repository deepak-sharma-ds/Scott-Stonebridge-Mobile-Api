<?php

namespace App\Http\Controllers\ShopifyApp;

use App\Http\Controllers\Controller;
use App\Http\Requests\ShopifyApp\FunnelFeedRequest;
use App\Services\Funnels\FeedResponder;
use App\Services\Funnels\FunnelTrackingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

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
    public function funnels(FunnelFeedRequest $request, FeedResponder $responder): Response
    {
        $body = $responder->build($request->validated());

        $json = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > (int) config('bundles.feed.warn_bytes', 200000)) {
            Log::info('Storefront feed: a large response.', ['bytes' => strlen($json), 'funnels' => count($body['funnels'])]);
        }

        return response($json, 200, ['Content-Type' => 'application/json']);
    }
}
