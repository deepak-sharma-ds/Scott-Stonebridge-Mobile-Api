<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use App\Services\Funnels\VariantRuleBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * `funnels:variant-rule-sizes` (ticket 03): a read-only report to size the shared bundle discount before the cutover.
 */
class VariantRuleSizesCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['bundles.funnel.variant_rules_max_bytes' => 4000]);
        Http::fake();
    }

    /**
     * @param  array<int, array{0: int, 1: int}>  $variants  [variant, product]
     */
    protected function funnel(array $variants, string $status = Funnel::ACTIVE, string $shop = 'a.myshopify.com'): Funnel
    {
        $funnel = Funnel::create([
            'shop_domain' => $shop, 'name' => 'Funnel', 'status' => $status,
            'trigger' => ['all' => true], 'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['variant_selection' => 'separate'], 'design' => [], 'translations' => [],
        ]);
        foreach ($variants as $position => [$variant, $product]) {
            $funnel->items()->create([
                'product_id' => "gid://shopify/Product/{$product}", 'variant_id' => "gid://shopify/ProductVariant/{$variant}", 'product_title' => "Product {$product}",
                'variant_title' => 'Default Title', 'price' => 10, 'quantity' => 1,
                'discount_type' => 'percentage', 'discount_value' => 10, 'position' => $position,
            ]);
        }

        return $funnel;
    }

    public function test_it_reports_funnels_per_variant_and_the_largest_lists(): void
    {
        $this->funnel([[11, 1], [21, 2]]);
        $this->funnel([[11, 1], [31, 3]]);
        $this->funnel([[11, 1], [41, 4]]);
        $this->funnel([[51, 5], [61, 6]], Funnel::INACTIVE);

        $this->artisan('funnels:variant-rule-sizes')
            ->expectsOutputToContain('Active funnels: 3')
            ->expectsOutputToContain('Variants with rules: 4. Funnels per variant: max 3, average 1.5.')
            ->expectsOutputToContain('Budget per variant: 4,000 bytes.')
            ->expectsOutputToContain('Variants over the budget: 0')
            ->expectsTable(['Variant', 'Funnels', 'Bytes'], [
                ['gid://shopify/ProductVariant/11', 3, $this->bytesOf(11)],
                ['gid://shopify/ProductVariant/21', 1, $this->bytesOf(21)],
            ])
            ->assertSuccessful();
    }

    public function test_it_counts_the_variants_over_the_budget_and_limits_the_list(): void
    {
        $this->funnel([[11, 1], [21, 2]]);
        $this->funnel([[11, 1], [31, 3]]);
        config(['bundles.funnel.variant_rules_max_bytes' => 150]);

        $this->artisan('funnels:variant-rule-sizes', ['--top' => 1])
            ->expectsOutputToContain('Variants over the budget: 1')
            ->assertSuccessful();
    }

    public function test_it_can_be_limited_to_one_shop(): void
    {
        $this->funnel([[11, 1], [21, 2]], Funnel::ACTIVE, 'a.myshopify.com');
        $this->funnel([[31, 3], [41, 4]], Funnel::ACTIVE, 'b.myshopify.com');

        $this->artisan('funnels:variant-rule-sizes', ['--shop' => 'b.myshopify.com'])
            ->expectsOutputToContain('Active funnels: 1')
            ->expectsOutputToContain('Variants with rules: 2.')
            ->assertSuccessful();
    }

    public function test_it_says_so_when_there_is_nothing_to_report_and_changes_nothing(): void
    {
        $this->artisan('funnels:variant-rule-sizes')
            ->expectsOutputToContain('Active funnels: 0')
            ->expectsOutputToContain('No variant has a rule')
            ->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(0, Funnel::count());
    }

    protected function bytesOf(int $variant): int
    {
        $builder = app(VariantRuleBuilder::class);

        return strlen($builder->encode($builder->forVariant("gid://shopify/ProductVariant/{$variant}")));
    }
}
