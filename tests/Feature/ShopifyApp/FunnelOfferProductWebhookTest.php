<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use App\Services\Bundles\BundleWebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * Product webhooks flag funnels for review per variant and never edit them (ADR 0031, ticket 06).
 */
class FunnelOfferProductWebhookTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
    }

    /**
     * Product 1 with variants S (11), M (12, the default) and L (13); product 2 with one variant (21). All priced 10.00.
     */
    protected function makeFunnel(string $mode, string $name = 'Funnel'): Funnel
    {
        $funnel = Funnel::create([
            'shop_domain' => self::SHOP, 'name' => $name, 'status' => Funnel::ACTIVE,
            'trigger' => ['all' => true], 'placements' => [], 'settings' => ['variant_selection' => $mode], 'design' => [], 'translations' => [],
        ]);

        foreach ([[1, 11, 'S', false], [1, 12, 'M', true], [1, 13, 'L', false], [2, 21, null, false]] as $position => [$product, $variant, $title, $default]) {
            $funnel->items()->create([
                'product_id' => "gid://shopify/Product/{$product}", 'variant_id' => self::variantId($variant),
                'product_title' => "Product {$product}", 'variant_title' => $title ?? 'Default Title', 'price' => 10,
                'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 10, 'position' => $position, 'is_default' => $default,
            ]);
        }

        return $funnel->fresh('items');
    }

    /**
     * Webhook payload of product 1 with the given variant numbers present (price as given).
     *
     * @param  array<int, int>  $present
     * @return array<string, mixed>
     */
    protected function payload(array $present, string $price = '10.00'): array
    {
        return [
            'id' => 1,
            'status' => 'active',
            'variants' => array_map(fn ($n) => ['id' => $n, 'price' => $price, 'sku' => "SKU{$n}"], $present),
        ];
    }

    protected function handle(string $topic, array $payload): void
    {
        app(BundleWebhookService::class)->handle($topic, $payload);
    }

    public function test_removing_one_variant_of_a_dropdown_product_flags_review_and_says_the_others_remain(): void
    {
        $funnel = $this->makeFunnel('dropdown');

        $this->handle('products/update', $this->payload([11, 12])); // L removed

        $funnel = $funnel->fresh();
        $this->assertTrue($funnel->needs_review);
        $this->assertSame('Offer variant Product 1 — L was removed in Shopify. 2 other variant(s) of Product 1 remain.', $funnel->review_reason);
    }

    public function test_removing_the_default_variant_says_so(): void
    {
        $funnel = $this->makeFunnel('dropdown');

        $this->handle('products/update', $this->payload([11, 13])); // M, the default, removed

        $this->assertSame(
            'Offer variant Product 1 — M was removed in Shopify. 2 other variant(s) of Product 1 remain. It was the default, so the first available variant is shown instead.',
            $funnel->fresh()->review_reason,
        );
    }

    public function test_removing_every_variant_says_none_remain(): void
    {
        $funnel = $this->makeFunnel('dropdown');

        $this->handle('products/update', $this->payload([]));

        $reason = $funnel->fresh()->review_reason;
        $this->assertTrue($funnel->fresh()->needs_review);
        foreach (['S', 'M', 'L'] as $title) {
            $this->assertStringContainsString("Offer variant Product 1 — {$title} was removed in Shopify.", $reason);
        }
        $this->assertStringContainsString('No other variants of Product 1 remain.', $reason);
        $this->assertStringNotContainsString('It was the default', $reason);
    }

    public function test_a_price_change_of_a_dropdown_variant_flags_it_by_name(): void
    {
        $funnel = $this->makeFunnel('dropdown');
        $payload = $this->payload([11, 12, 13]);
        $payload['variants'][2]['price'] = '12.50'; // L

        $this->handle('products/update', $payload);

        $this->assertSame('Price of Product 1 — L changed from 10.00 to 12.50. Check the discount and MAP.', $funnel->fresh()->review_reason);
    }

    public function test_deleting_a_dropdown_product_says_none_of_its_variants_remain(): void
    {
        $funnel = $this->makeFunnel('dropdown');

        $this->handle('products/delete', ['id' => 1]);

        $this->assertSame('Offer product Product 1 was deleted in Shopify, so none of its variants remain.', $funnel->fresh()->review_reason);
        $this->assertTrue($funnel->fresh()->needs_review);
    }

    public function test_a_single_variant_product_in_a_dropdown_funnel_keeps_the_plain_wording(): void
    {
        $funnel = $this->makeFunnel('dropdown');

        $this->handle('products/update', ['id' => 2, 'variants' => []]);
        $this->assertSame('Offer variant Product 2 was removed in Shopify.', $funnel->fresh()->review_reason);

        $this->handle('products/delete', ['id' => 2]);
        $this->assertSame('Offer product Product 2 was deleted in Shopify.', $funnel->fresh()->review_reason);
    }

    public function test_separate_funnels_keep_the_exact_current_wording(): void
    {
        $funnel = $this->makeFunnel('separate');

        $this->handle('products/update', $this->payload([11, 12])); // L removed
        $this->assertSame('Offer variant Product 1 — L was removed in Shopify.', $funnel->fresh()->review_reason);

        $payload = $this->payload([11, 12, 13]);
        $payload['variants'][0]['price'] = '11.00';
        $this->handle('products/update', $payload);
        $this->assertSame('Price of Product 1 — S changed from 10.00 to 11.00. Check the discount and MAP.', $funnel->fresh()->review_reason);

        $this->handle('products/delete', ['id' => 1]);
        $this->assertSame('Offer product Product 1 — L was deleted in Shopify.', $funnel->fresh()->review_reason);
    }

    public function test_nothing_changed_means_no_flag(): void
    {
        $funnel = $this->makeFunnel('dropdown');

        $this->handle('products/update', $this->payload([11, 12, 13]));

        $this->assertFalse($funnel->fresh()->needs_review);
        $this->assertNull($funnel->fresh()->review_reason);
    }

    public function test_the_webhook_only_flags_and_never_edits_the_funnel(): void
    {
        $funnel = $this->makeFunnel('dropdown');
        $before = $funnel->items->map->only(['variant_id', 'is_default', 'position', 'quantity', 'discount_value'])->all();

        $this->handle('products/update', $this->payload([11, 13])); // the default M removed

        $funnel = $funnel->fresh('items');
        $this->assertSame($before, $funnel->items->map->only(['variant_id', 'is_default', 'position', 'quantity', 'discount_value'])->all());
        $this->assertSame(Funnel::ACTIVE, $funnel->status);
        $this->assertSame('dropdown', $funnel->settings['variant_selection']);
    }

    public function test_each_funnel_gets_its_own_reason(): void
    {
        $dropdown = $this->makeFunnel('dropdown', 'Dropdown');
        $separate = $this->makeFunnel('separate', 'Separate');
        $untouched = $this->makeFunnel('dropdown', 'Other product');
        $untouched->items()->where('product_id', 'gid://shopify/Product/1')->delete();

        $this->handle('products/update', $this->payload([11, 12])); // L removed

        $this->assertStringContainsString('remain', $dropdown->fresh()->review_reason);
        $this->assertSame('Offer variant Product 1 — L was removed in Shopify.', $separate->fresh()->review_reason);
        $this->assertFalse($untouched->fresh()->needs_review);
    }
}
