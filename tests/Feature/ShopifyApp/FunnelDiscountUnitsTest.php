<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\FunnelItem;
use App\Services\Funnels\FunnelDefaults;
use App\Services\Funnels\FunnelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * A percentage bundle discount applies to every unit of the product's bundle line, however many the cart holds;
 * a fixed amount is taken off once per complete bundle. The Function applies this; the backend only has to say
 * the same thing in its prices, totals and messages.
 */
class FunnelDiscountUnitsTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(string $variant, int $product, int $quantity, string $type, float $value): array
    {
        return [
            'product_id' => "gid://shopify/Product/{$product}",
            'variant_id' => "gid://shopify/ProductVariant/{$variant}",
            'quantity' => $quantity,
            'discount_type' => $type,
            'discount_value' => $value,
            'is_default' => false,
            'position' => 0,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    protected function functionConfig(array $rows): array
    {
        $label = fn (string $type, float $value) => FunnelService::discountLabel(
            FunnelDefaults::translations()['discount_title'],
            $type,
            $value,
            fn (float $amount) => '£'.number_format($amount, 2, '.', ''),
        );

        return app(FunnelService::class)->functionConfig(1, FunnelDefaults::settings(), $rows, $label);
    }

    public function test_a_percentage_price_per_unit_does_not_depend_on_the_bundle_quantity(): void
    {
        $this->assertSame(60.0, FunnelItem::discountedPrice(100, FunnelItem::PERCENTAGE, 40, 1));
        $this->assertSame(60.0, FunnelItem::discountedPrice(100, FunnelItem::PERCENTAGE, 40, 2));
        $this->assertSame(60.0, FunnelItem::discountedPrice(100, FunnelItem::PERCENTAGE, 40, 5));
    }

    public function test_a_percentage_bundle_line_is_every_unit_at_the_discounted_price(): void
    {
        $this->assertSame(60.0, FunnelItem::discountedLine(100, FunnelItem::PERCENTAGE, 40, 1));
        $this->assertSame(120.0, FunnelItem::discountedLine(100, FunnelItem::PERCENTAGE, 40, 2));
    }

    public function test_a_fixed_amount_is_taken_off_the_bundle_line_once(): void
    {
        $this->assertSame(180.0, FunnelItem::discountedLine(100, FunnelItem::FIXED, 20, 2));
        $this->assertSame(90.0, FunnelItem::discountedPrice(100, FunnelItem::FIXED, 20, 2));
    }

    public function test_the_function_message_for_a_percentage_line_is_the_same_for_one_or_several_units(): void
    {
        $config = $this->functionConfig([
            $this->row('1', 1, 1, 'percentage', 40),
            $this->row('2', 2, 3, 'percentage', 40),
        ]);

        $this->assertSame('BUNDLE OFFER 40% OFF', $config['items'][0]['message']);
        $this->assertSame('BUNDLE OFFER 40% OFF', $config['items'][1]['message']);
        $this->assertSame([1, 3], array_column($config['items'], 'qty'));
        $this->assertSame(['percentage', 'percentage'], array_column($config['items'], 'type'));
        $this->assertSame([40.0, 40.0], array_column($config['items'], 'value'));
    }

    public function test_the_function_message_for_a_fixed_line_names_the_amount_for_the_whole_line(): void
    {
        $config = $this->functionConfig([$this->row('1', 1, 2, 'fixed', 20)]);

        $this->assertSame('BUNDLE OFFER £20.00 OFF', $config['items'][0]['message']);
        $this->assertSame(2, $config['items'][0]['qty']);
    }

    public function test_the_offer_product_lines_carry_the_same_percentage_value_as_the_flat_items(): void
    {
        $config = $this->functionConfig([$this->row('1', 1, 2, 'percentage', 40), $this->row('2', 2, 1, 'percentage', 40)]);

        $this->assertSame(
            array_column($config['items'], 'value'),
            array_map(fn ($p) => $p['variants'][0]['value'], $config['offer_products']),
        );
    }
}
