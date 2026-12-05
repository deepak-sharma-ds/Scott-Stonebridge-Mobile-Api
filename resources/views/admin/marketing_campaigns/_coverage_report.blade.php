{{-- Coverage Gaps: Vip Products in funnels with this campaign's products that are not linked to the campaign. Informational only. --}}
@if (!empty($coverage['funnels']))
    <div class="alert alert-warning" style="margin-bottom:1.5rem;">
        <div style="font-weight:700;">Coverage gaps ({{ $coverage['uncovered']->count() }} Vip {{ \Illuminate\Support\Str::plural('product', $coverage['uncovered']->count()) }} not linked to this campaign)</div>
        <div style="margin-top:0.25rem;font-size:0.875rem;">
            Customers who buy these together with this campaign's products will have their readings held in Needs Review. Nothing is blocked; link the products to this campaign to cover them.
        </div>
        <ul style="margin:0.5rem 0 0;padding-left:1.25rem;">
            @foreach ($coverage['funnels'] as $row)
                <li>
                    Funnel <strong>{{ $row['funnel']->name }}</strong>:
                    {{ $row['uncovered']->pluck('title')->implode(', ') }}
                </li>
            @endforeach
        </ul>
    </div>
@endif
