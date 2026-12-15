<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\MarketingCampaignRequest;
use App\Models\CampaignDelivery;
use App\Models\CampaignProduct;
use App\Models\MarketingCampaign;
use App\Services\CampaignEmail\CampaignCoverageService;
use App\Services\CampaignEmail\CampaignLinkGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Throwable;

class MarketingCampaignController extends Controller
{
    public function __construct(
        private readonly CampaignLinkGenerator $linkGenerator,
        private readonly CampaignCoverageService $coverage
    ) {}

    public function index()
    {
        $campaigns = MarketingCampaign::withCount('campaignProducts')
            ->orderBy('name')
            ->paginate(15);

        return view('admin.marketing_campaigns.index', compact('campaigns'));
    }

    public function create()
    {
        return view('admin.marketing_campaigns.create');
    }

    public function store(MarketingCampaignRequest $request): RedirectResponse
    {
        try {
            $campaign = MarketingCampaign::create($request->validated());

            return redirect()
                ->route('admin.marketing-campaigns.show', $campaign)
                ->with('success', 'Campaign created successfully.');
        } catch (Throwable $e) {
            report($e);

            return back()->withInput()->with('error', 'Failed to create campaign: '.$e->getMessage());
        }
    }

    public function show(MarketingCampaign $marketingCampaign)
    {
        $marketingCampaign->load(['campaignProducts.response']);

        $campaignLinks = $marketingCampaign->campaignProducts
            ->mapWithKeys(fn (CampaignProduct $campaignProduct) => [
                $campaignProduct->id => $this->linkGenerator->generate($campaignProduct),
            ]);

        // Unsent deliveries read the live response text at send time, so an
        // edit to a response reaches every one of them. Surfaced in the form.
        $unsentCounts = CampaignDelivery::query()
            ->whereIn('campaign_product_id', $marketingCampaign->campaignProducts->pluck('id'))
            ->whereIn('status', [CampaignDelivery::STATUS_PENDING, CampaignDelivery::STATUS_SENDING])
            ->selectRaw('campaign_product_id, count(*) as total')
            ->groupBy('campaign_product_id')
            ->pluck('total', 'campaign_product_id');

        return view('admin.marketing_campaigns.show', [
            'campaign' => $marketingCampaign,
            'campaignLinks' => $campaignLinks,
            'unsentCounts' => $unsentCounts,
            'coverage' => $this->coverage->reportForCampaign($marketingCampaign),
        ]);
    }

    public function edit(MarketingCampaign $marketingCampaign)
    {
        return view('admin.marketing_campaigns.edit', ['campaign' => $marketingCampaign]);
    }

    public function update(MarketingCampaignRequest $request, MarketingCampaign $marketingCampaign): RedirectResponse
    {
        try {
            $marketingCampaign->update($request->validated());

            return redirect()
                ->route('admin.marketing-campaigns.show', $marketingCampaign)
                ->with('success', 'Campaign updated successfully.');
        } catch (Throwable $e) {
            report($e);

            return back()->withInput()->with('error', 'Failed to update campaign: '.$e->getMessage());
        }
    }

    public function destroy(MarketingCampaign $marketingCampaign): RedirectResponse
    {
        $open = CampaignDelivery::open()
            ->whereIn('campaign_product_id', $marketingCampaign->campaignProducts()->select('id'))
            ->count();

        if ($open > 0) {
            return back()->with('error', "Cannot delete this campaign: {$open} ".Str::plural('delivery', $open).' still open (pending, sending or Needs Review). Send, cancel or resolve them first.');
        }

        try {
            $marketingCampaign->delete();

            return redirect()
                ->route('admin.marketing-campaigns.index')
                ->with('success', 'Campaign deleted.');
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', 'Cannot delete: '.$e->getMessage());
        }
    }
}
