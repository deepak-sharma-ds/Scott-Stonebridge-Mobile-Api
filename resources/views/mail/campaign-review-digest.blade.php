<!DOCTYPE html>
<html lang="en" style="font-family: Arial, sans-serif; background-color: #f6f6f6; padding: 20px;">
<head>
    <meta charset="UTF-8" />
    <title>Campaign deliveries need review</title>
</head>
<body style="max-width: 720px; margin: auto; background: #ffffff; padding: 24px; border-radius: 6px; color: #333;">

    <h2 style="color: #b36b00; margin: 0 0 8px 0;">Campaign deliveries need review</h2>
    <p style="margin: 0 0 16px 0; color: #777; font-size: 13px;">{{ $label }}</p>

    <p style="color: #555;">
        {{ $deliveries->count() }} {{ \Illuminate\Support\Str::plural('delivery', $deliveries->count()) }}
        {{ $deliveries->count() === 1 ? 'is' : 'are' }} held. Nothing is sent to the customer until an admin releases it.
    </p>

    <table style="width: 100%; border-collapse: collapse; margin-top: 18px; font-size: 13px;">
        <tr style="background: #fafafa; text-align: left;">
            <th style="padding: 8px; border: 1px solid #e0e0e0;">Order</th>
            <th style="padding: 8px; border: 1px solid #e0e0e0;">Customer</th>
            <th style="padding: 8px; border: 1px solid #e0e0e0;">Reason</th>
            <th style="padding: 8px; border: 1px solid #e0e0e0;">Held for</th>
        </tr>
        @foreach($deliveries as $delivery)
            <tr>
                <td style="padding: 8px; border: 1px solid #e0e0e0;">
                    <a href="{{ route('admin.campaign_deliveries.show', $delivery) }}">#{{ $delivery->shopify_order_id }}</a>
                    <div style="color: #999; font-size: 11px;">unit {{ $delivery->unit }}</div>
                </td>
                <td style="padding: 8px; border: 1px solid #e0e0e0;">
                    {{ $delivery->customer_email ?: 'no email' }}
                    <div style="color: #999; font-size: 11px;">{{ $delivery->campaignProduct?->product_title ?? '—' }}</div>
                </td>
                <td style="padding: 8px; border: 1px solid #e0e0e0; color: #b00020;">
                    {{ $delivery->review_message }}
                    @if($delivery->review_reason)
                        <div style="color: #555; font-size: 11px; margin-top: 4px;">Next step: {{ $delivery->review_reason->nextStep() }}</div>
                    @endif
                </td>
                <td style="padding: 8px; border: 1px solid #e0e0e0;">
                    {{ $delivery->needs_review_at?->diffForHumans(null, true) ?? '—' }}
                </td>
            </tr>
        @endforeach
    </table>

    <p style="margin-top: 20px;">
        <a href="{{ route('admin.campaign_deliveries.index', ['status' => \App\Models\CampaignDelivery::STATUS_NEEDS_REVIEW]) }}">Open the Needs Review list</a>
    </p>

    <p style="font-size: 12px; color: #999; margin-top: 24px;">
        You receive this digest while deliveries stay in Needs Review. Releasing or cancelling them removes them from it.
    </p>

</body>
</html>
