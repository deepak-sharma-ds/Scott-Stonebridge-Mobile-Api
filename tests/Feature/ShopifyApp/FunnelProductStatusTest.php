<?php

namespace Tests\Feature\ShopifyApp;

use App\Services\Funnels\FunnelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

class FunnelProductStatusTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
    }

    /**
     * @param  array{status?: string, channels?: ?array}  $first
     */
    protected function prepareWithFirst(array $first): array
    {
        $this->fakeCatalog([$this->variantNode(1, $first), $this->variantNode(2)]);

        return app(FunnelService::class)->prepare($this->funnelInput([$this->offerItem(1), $this->offerItem(2)]));
    }

    public function test_unlisted_product_is_treated_like_an_active_one(): void
    {
        $prepared = $this->prepareWithFirst(['status' => 'UNLISTED']);

        $this->assertSame([], $prepared['errors']);
        $this->assertSame([], array_values(array_filter($prepared['warnings'], fn ($w) => str_contains($w, 'UNLISTED') || str_contains($w, 'draft'))));
    }

    public function test_draft_product_is_allowed_with_a_warning(): void
    {
        $prepared = $this->prepareWithFirst(['status' => 'DRAFT']);

        $this->assertSame([], $prepared['errors']);
        $this->assertContains(
            "Product 1 is a draft product in Shopify. Customers can't buy it until it is made active or unlisted, so this offer stays hidden or unavailable until then.",
            $prepared['warnings']
        );
    }

    public function test_draft_product_on_no_sales_channel_is_not_blocked(): void
    {
        $prepared = $this->prepareWithFirst(['status' => 'DRAFT', 'channels' => []]);

        $this->assertSame([], $prepared['errors']);
    }

    public function test_active_product_missing_from_the_online_store_is_still_an_error(): void
    {
        $prepared = $this->prepareWithFirst(['status' => 'ACTIVE', 'channels' => ['Point of Sale']]);

        $this->assertCount(1, $prepared['errors']);
        $this->assertStringContainsString("Product 1 isn't published on the Online Store", $prepared['errors'][0]);
    }

    public function test_unlisted_product_missing_from_the_online_store_is_still_an_error(): void
    {
        $prepared = $this->prepareWithFirst(['status' => 'UNLISTED', 'channels' => []]);

        $this->assertCount(1, $prepared['errors']);
        $this->assertStringContainsString("Product 1 isn't published on the Online Store", $prepared['errors'][0]);
    }

    public function test_other_statuses_keep_the_generic_warning(): void
    {
        $prepared = $this->prepareWithFirst(['status' => 'ARCHIVED']);

        $this->assertContains('Product 1 is ARCHIVED in Shopify.', $prepared['warnings']);
        $this->assertSame([], $prepared['errors']);
    }

    public function test_unknown_channels_skip_the_online_store_check(): void
    {
        $node = $this->variantNode(1);
        unset($node['product']['resourcePublicationsV2']);
        $this->fakeCatalog([$node, $this->variantNode(2)]);

        $prepared = app(FunnelService::class)->prepare($this->funnelInput([$this->offerItem(1), $this->offerItem(2)]));

        $this->assertSame([], $prepared['errors']);
    }
}
