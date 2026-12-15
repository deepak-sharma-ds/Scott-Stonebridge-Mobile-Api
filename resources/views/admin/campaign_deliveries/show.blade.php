@extends('admin.layouts.app')

@section('page-title', 'Campaign Delivery Detail')

@php
    $badgeFor = [
        'pending'   => 'warning',
        'generated' => 'info',
        'sending'   => 'info',
        'sent'      => 'success',
        'failed'    => 'danger',
        'cancelled' => 'secondary',
        'needs_review' => 'warning',
    ];
    $statuses = \App\Models\CampaignDelivery::statusLabels();
    $campaign = $delivery->campaignProduct?->marketingCampaign;
    $response = $delivery->campaignProduct?->response;
@endphp

@section('content')
<div class="container-fluid">

    @include('admin.components.page-header', [
        'title'    => 'Delivery #' . $delivery->id,
        'subtitle' => $delivery->campaignProduct?->product_title ?? 'Campaign delivery',
        'action'   => '<div style="display:inline-flex;gap:0.5rem;">'
            . '<a href="' . route('admin.campaign_deliveries.edit', $delivery) . '" class="btn btn-warning">Edit</a>'
            . '<a href="' . route('admin.campaign_deliveries.index') . '" class="btn btn-secondary">← Back</a>'
            . '</div>',
    ])

    <div style="display:grid;grid-template-columns:1fr 320px;gap:1.25rem;align-items:start;">

        {{-- Main column --}}
        <div style="display:flex;flex-direction:column;gap:1.25rem;">
            @include('admin.campaign_deliveries._needs_review', ['delivery' => $delivery])

            <div class="card p-4">
                <h3 style="margin:0 0 1rem;font-size:1rem;">Campaign Pairing</h3>
                @if($campaign)
                    <dl style="margin:0;display:flex;flex-direction:column;gap:0.5rem;font-size:0.875rem;">
                        <div>
                            <dt style="color:var(--text-muted);">Marketing Campaign</dt>
                            <dd style="margin:0.125rem 0 0;">
                                <a href="{{ route('admin.marketing-campaigns.show', $campaign) }}">{{ $campaign->name }}</a>
                                <span style="color:var(--text-muted);">({{ $campaign->campaign_key }})</span>
                            </dd>
                        </div>
                        <div>
                            <dt style="color:var(--text-muted);">Campaign Product</dt>
                            <dd style="margin:0.125rem 0 0;color:var(--text-primary);">{{ $delivery->campaignProduct->product_title ?? '—' }}</dd>
                        </div>
                    </dl>
                @else
                    <p style="color:var(--text-muted);margin:0;">No Campaign Product resolved — this delivery is an Attribution Failure. Use Edit to re-pair it.</p>
                @endif
            </div>

            <div class="card p-4">
                <h3 style="margin:0 0 1rem;font-size:1rem;">Campaign Response (read-only)</h3>
                @if($response)
                    <div class="response-body">{!! \App\Support\SafeHtml::clean($response->body) !!}</div>
                    <p style="color:var(--text-muted);font-size:0.75rem;margin-top:0.75rem;">
                        Source: {{ \App\Models\CampaignProductResponse::sourceLabels()[$response->source] ?? $response->source }}
                        — edit the response itself on the <a href="{{ $campaign ? route('admin.marketing-campaigns.show', $campaign) : '#' }}">Marketing Campaign page</a>.
                    </p>
                @else
                    <p style="color:var(--text-muted);margin:0;">No response generated for this pairing yet.</p>
                @endif
                @if($delivery->error_message)
                    <div class="alert alert-danger" style="margin-top:1rem;">{{ $delivery->error_message }}</div>
                @endif
            </div>

            @include('admin.components.delivery-audit-card', ['delivery' => $delivery])

            @include('admin.components.email-preview', [
                'previewUrl' => route('admin.campaign_deliveries.preview', $delivery),
                'title' => 'Email Preview',
            ])
        </div>

        {{-- Side meta --}}
        <div class="card p-4">
            <h3 style="margin:0 0 1rem;font-size:1rem;">Details</h3>
            <dl style="margin:0;display:flex;flex-direction:column;gap:0.75rem;font-size:0.875rem;">
                <div>
                    <dt style="color:var(--text-muted);">Status</dt>
                    <dd style="margin:0.125rem 0 0;">
                        <x-admin.badge :type="$badgeFor[$delivery->status] ?? 'secondary'">
                            {{ $statuses[$delivery->status] ?? ucfirst($delivery->status) }}
                        </x-admin.badge>
                    </dd>
                </div>
                <div><dt style="color:var(--text-muted);">Customer</dt><dd style="margin:0.125rem 0 0;color:var(--text-primary);">{{ $delivery->customer_name ?: '—' }}</dd></div>
                <div><dt style="color:var(--text-muted);">Email</dt><dd style="margin:0.125rem 0 0;color:var(--text-primary);">{{ $delivery->customer_email }}</dd></div>
                <div><dt style="color:var(--text-muted);">Order</dt><dd style="margin:0.125rem 0 0;color:var(--text-primary);">#{{ $delivery->shopify_order_id }}</dd></div>
                <div><dt style="color:var(--text-muted);">Line Item</dt><dd style="margin:0.125rem 0 0;color:var(--text-primary);">#{{ $delivery->shopify_line_item_id }} (unit {{ $delivery->unit }})</dd></div>
                <div><dt style="color:var(--text-muted);">Attempts</dt><dd style="margin:0.125rem 0 0;color:var(--text-primary);">{{ $delivery->attempts }}</dd></div>
                <div><dt style="color:var(--text-muted);">Scheduled</dt><dd style="margin:0.125rem 0 0;color:var(--text-primary);">{{ $delivery->scheduled_at?->format('d M Y H:i') ?? '—' }}</dd></div>
                <div><dt style="color:var(--text-muted);">Expedited</dt><dd style="margin:0.125rem 0 0;color:var(--text-primary);">{{ $delivery->expedited_at?->format('d M Y H:i') ?? '—' }}</dd></div>
                <div><dt style="color:var(--text-muted);">Sent</dt><dd style="margin:0.125rem 0 0;color:var(--text-primary);">{{ $delivery->sent_at?->format('d M Y H:i') ?? '—' }}</dd></div>
                @if($delivery->released_at)
                    <div><dt style="color:var(--text-muted);">Released by</dt><dd style="margin:0.125rem 0 0;color:var(--text-primary);">{{ $delivery->releasedBy?->name ?? 'Unknown admin' }} ({{ $delivery->released_at->format('d M Y H:i') }})</dd></div>
                @endif
                @if($delivery->cancelled_at)
                    <div><dt style="color:var(--text-muted);">Cancelled by</dt><dd style="margin:0.125rem 0 0;color:var(--text-primary);">{{ $delivery->cancelledBy?->name ?? 'Shopify (order cancelled or refunded)' }} ({{ $delivery->cancelled_at->format('d M Y H:i') }})</dd></div>
                @endif
                <div><dt style="color:var(--text-muted);">Fulfilled</dt><dd style="margin:0.125rem 0 0;color:var(--text-primary);">{{ $delivery->fulfilled_at?->format('d M Y H:i') ?? '—' }}</dd></div>
                <div><dt style="color:var(--text-muted);">Created</dt><dd style="margin:0.125rem 0 0;color:var(--text-primary);">{{ $delivery->created_at?->format('d M Y H:i') }}</dd></div>
            </dl>

            @include('admin.campaign_deliveries._actions', ['delivery' => $delivery])
        </div>

    </div>
</div>
@endsection
