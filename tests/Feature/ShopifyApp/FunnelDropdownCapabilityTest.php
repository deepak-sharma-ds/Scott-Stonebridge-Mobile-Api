<?php

namespace Tests\Feature\ShopifyApp;

use App\Services\Funnels\FunnelDefaults;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * Whether the variant dropdown can be used at all, apart from what new funnels start with (ticket 10).
 */
class FunnelDropdownCapabilityTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
    }

    protected function defaults()
    {
        return $this->getJson('/api/shopify-app/funnels/defaults', $this->sessionHeaders())->assertOk();
    }

    /**
     * @return array<int, array{string, string, bool}>
     */
    public static function modes(): array
    {
        return [
            'function, new funnels start separate' => ['function', 'separate', true],
            'function, new funnels start dropdown' => ['function', 'dropdown', true],
            'native, new funnels start separate' => ['native', 'separate', false],
            'native, env says dropdown' => ['native', 'dropdown', false],
        ];
    }

    #[DataProvider('modes')]
    public function test_the_defaults_say_whether_the_dropdown_is_available(string $mode, string $envDefault, bool $available): void
    {
        config(['bundles.discount_mode' => $mode, 'bundles.funnel.variant_selection' => $envDefault]);

        $this->defaults()->assertJsonPath('capabilities.variant_dropdown', $available);
        $this->assertSame($available, FunnelDefaults::variantDropdownAvailable());
    }

    public function test_the_starting_setting_is_unchanged_by_the_flag(): void
    {
        config(['bundles.discount_mode' => 'function', 'bundles.funnel.variant_selection' => 'separate']);
        $this->defaults()
            ->assertJsonPath('settings.variant_selection', 'separate')
            ->assertJsonPath('capabilities.variant_dropdown', true);

        config(['bundles.funnel.variant_selection' => 'dropdown']);
        $this->defaults()->assertJsonPath('settings.variant_selection', 'dropdown');

        config(['bundles.discount_mode' => 'native']);
        $this->defaults()
            ->assertJsonPath('settings.variant_selection', 'separate')
            ->assertJsonPath('capabilities.variant_dropdown', false);
    }

    public function test_a_dropdown_funnel_is_accepted_in_function_mode_even_when_new_funnels_start_separate(): void
    {
        config(['bundles.discount_mode' => 'function', 'bundles.funnel.variant_selection' => 'separate']);
        $this->fakeCatalog([$this->variantNode(11, ['product' => 1]), $this->variantNode(12, ['product' => 1]), $this->variantNode(21, ['product' => 2])]);

        $this->preview('dropdown')->assertOk()->assertJsonPath('errors', []);
    }

    public function test_a_dropdown_funnel_is_refused_in_native_mode(): void
    {
        config(['bundles.discount_mode' => 'native']);
        $this->fakeCatalog([$this->variantNode(11, ['product' => 1]), $this->variantNode(12, ['product' => 1]), $this->variantNode(21, ['product' => 2])]);

        $errors = $this->preview('dropdown')->assertOk()->json('errors');

        $this->assertStringContainsString('needs the function discount mode', implode(' ', $errors));
    }

    protected function preview(string $mode)
    {
        return $this->postJson('/api/shopify-app/funnels/preview', [
            'items' => [$this->offerItem(11, 1) + ['is_default' => true], $this->offerItem(12, 1), $this->offerItem(21, 1)],
            'trigger' => ['all' => true],
            'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['variant_selection' => $mode],
        ], $this->sessionHeaders());
    }
}
