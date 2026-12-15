<?php

namespace Tests\Feature\Services\CampaignEmail;

use App\Models\CampaignProduct;
use App\Models\Funnels\Funnel;
use App\Models\MarketingCampaign;
use App\Models\UnlistedProduct;
use App\Models\User;
use App\Services\CampaignEmail\CampaignCoverageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CampaignCoverageServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): CampaignCoverageService
    {
        return app(CampaignCoverageService::class);
    }

    private function product(int $id, bool $vip = true): UnlistedProduct
    {
        return UnlistedProduct::create([
            'shopify_product_id' => $id,
            'title' => "Product {$id}",
            'is_vip' => $vip,
            'is_published' => true,
        ]);
    }

    private function campaign(string $key = 'spring', string $status = MarketingCampaign::STATUS_ACTIVE): MarketingCampaign
    {
        return MarketingCampaign::create(['campaign_key' => $key, 'name' => ucfirst($key), 'status' => $status]);
    }

    private function link(MarketingCampaign $campaign, int $productId): void
    {
        CampaignProduct::create([
            'marketing_campaign_id' => $campaign->id,
            'shopify_product_id' => $productId,
            'shopify_variant_id' => $productId * 10,
        ]);
    }

    /**
     * @param  array<int, int>  $productIds
     */
    private function funnel(array $productIds, string $name = 'Bundle'): Funnel
    {
        $funnel = Funnel::create([
            'shop_domain' => 'shop.myshopify.com',
            'name' => $name,
            'trigger' => ['products' => []],
            'placements' => [],
            'settings' => [],
            'design' => [],
            'translations' => [],
        ]);

        foreach ($productIds as $position => $id) {
            $funnel->items()->create([
                'product_id' => 'gid://shopify/Product/'.$id,
                'variant_id' => 'gid://shopify/ProductVariant/'.($id * 10),
                'product_title' => "Product {$id}",
                'position' => $position,
            ]);
        }

        return $funnel->load('items');
    }

    public function test_a_two_product_funnel_with_one_unlinked_vip_product_is_a_gap(): void
    {
        $this->product(1);
        $this->product(2);
        $campaign = $this->campaign();
        $this->link($campaign, 1);

        $gaps = $this->service()->gapsForProducts([1, 2]);

        $this->assertSame([2], $gaps[$campaign->id]['uncovered']->pluck('shopify_product_id')->all());
        $this->assertStringContainsString('Product 2', $this->service()->warningsForProducts([1, 2])[0]);
    }

    public function test_an_n_product_funnel_lists_every_uncovered_product(): void
    {
        foreach ([1, 2, 3, 4] as $id) {
            $this->product($id);
        }
        $campaign = $this->campaign();
        $this->link($campaign, 1);
        $this->link($campaign, 2);

        $gaps = $this->service()->gapsForProducts([1, 2, 3, 4]);

        $this->assertSame([3, 4], $gaps[$campaign->id]['uncovered']->pluck('shopify_product_id')->all());
    }

    public function test_fully_covered_funnels_and_non_vip_products_raise_nothing(): void
    {
        $this->product(1);
        $this->product(2);
        $this->product(3, vip: false);
        $campaign = $this->campaign();
        $this->link($campaign, 1);
        $this->link($campaign, 2);

        $this->assertSame([], $this->service()->gapsForProducts([1, 2, 3]));
    }

    public function test_a_funnel_with_no_linked_product_raises_nothing(): void
    {
        $this->product(1);
        $this->product(2);
        $this->campaign();

        $this->assertSame([], $this->service()->gapsForProducts([1, 2]));
    }

    public function test_inactive_campaigns_are_ignored_for_funnel_warnings(): void
    {
        $this->product(1);
        $this->product(2);
        $this->link($this->campaign('old', MarketingCampaign::STATUS_ARCHIVED), 1);

        $this->assertSame([], $this->service()->gapsForProducts([1, 2]));
    }

    public function test_funnel_product_ids_include_trigger_products_and_gid_items(): void
    {
        $funnel = $this->funnel([1]);

        $ids = $this->service()->funnelProductIds($funnel->items, ['products' => [['id' => 'gid://shopify/Product/2']]]);

        $this->assertSame([1, 2], $ids);
    }

    public function test_campaign_report_lists_every_uncovered_product_and_the_funnels_involved(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->product($id);
        }
        $campaign = $this->campaign();
        $this->link($campaign, 1);
        $this->funnel([1, 2], 'Pair');
        $this->funnel([1, 2, 3], 'Triple');
        $this->funnel([2, 3], 'Unrelated');

        $report = $this->service()->reportForCampaign($campaign);

        $this->assertSame(['Pair', 'Triple'], array_map(fn ($r) => $r['funnel']->name, $report['funnels']));
        $this->assertSame([2, 3], $report['uncovered']->pluck('shopify_product_id')->sort()->values()->all());
    }

    public function test_linking_a_product_warns_about_funnels_that_pair_it_with_unlinked_vip_products(): void
    {
        $this->product(1);
        $this->product(2);
        $this->product(3);
        $campaign = $this->campaign();
        $this->link($campaign, 1);
        $this->funnel([1, 2, 3], 'Triple');
        $this->funnel([2, 3], 'Elsewhere');

        $warnings = $this->service()->warningsForLinkedProduct($campaign, 1);

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('Triple', $warnings[0]);
        $this->assertStringContainsString('Product 2, Product 3', $warnings[0]);
        $this->assertSame([], $this->service()->warningsForLinkedProduct($campaign, 99));
    }

    public function test_the_campaign_page_shows_the_coverage_warning_and_nothing_is_blocked(): void
    {
        $this->product(1);
        $this->product(2);
        $campaign = $this->campaign();
        $this->link($campaign, 1);
        $this->funnel([1, 2], 'Pair');

        $this->actingAs(User::factory()->create())
            ->get(route('admin.marketing-campaigns.show', $campaign))
            ->assertOk()
            ->assertSee('Coverage gaps')
            ->assertSee('Pair')
            ->assertSee('Product 2');
    }

    public function test_a_covered_campaign_page_shows_no_warning(): void
    {
        $this->product(1);
        $campaign = $this->campaign();
        $this->link($campaign, 1);
        $this->funnel([1]);

        $this->actingAs(User::factory()->create())
            ->get(route('admin.marketing-campaigns.show', $campaign))
            ->assertOk()
            ->assertDontSee('Coverage gaps');
    }
}
