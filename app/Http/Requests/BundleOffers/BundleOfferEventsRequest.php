<?php

namespace App\Http\Requests\BundleOffers;

use App\Http\Requests\BaseApiRequest;
use App\Services\Funnels\FunnelTrackingService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Funnel events from the mobile app: an offer shown, accepted, rejected, or the shopper going to checkout.
 */
class BundleOfferEventsRequest extends BaseApiRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'events' => ['required', 'array', 'min:1', 'max:50'],
            'events.*.funnel_id' => ['required', 'integer', 'min:1'],
            'events.*.type' => ['required', Rule::in(array_keys(FunnelTrackingService::EVENTS))],
        ];
    }
}
