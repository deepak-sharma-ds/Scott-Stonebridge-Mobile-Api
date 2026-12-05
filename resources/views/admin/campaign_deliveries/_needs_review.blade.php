{{-- Needs Review panel: marker, specific reason, plain next step, time held. --}}
@if($delivery->isNeedsReview())
    <div class="alert alert-warning" style="margin:0;">
        <div style="font-weight:700;">Manual review needed</div>
        <div style="margin-top:0.25rem;">{{ $delivery->review_message ?? $delivery->review_reason?->message() }}</div>
        @if($delivery->review_reason)
            <div style="margin-top:0.5rem;font-size:0.8125rem;"><strong>Next step:</strong> {{ $delivery->review_reason->nextStep() }}</div>
        @endif
        @if($delivery->isPartlyRefunded())
            <div style="margin-top:0.5rem;font-size:0.8125rem;"><strong>Partly refunded:</strong> {{ $delivery->line_refunded_quantity }} unit(s) of this order line were refunded in Shopify.</div>
        @endif
        @if($delivery->needs_review_at)
            <div style="margin-top:0.5rem;font-size:0.75rem;">Held for {{ $delivery->needs_review_at->diffForHumans(null, true) }} (since {{ $delivery->needs_review_at->format('d M Y H:i') }})</div>
        @endif
    </div>
@endif
