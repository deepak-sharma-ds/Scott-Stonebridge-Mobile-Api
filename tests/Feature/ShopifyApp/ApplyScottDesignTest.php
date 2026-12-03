<?php

namespace Tests\Feature\ShopifyApp;

use App\Console\Commands\ApplyScottDesign;
use App\Http\Requests\ShopifyApp\FunnelRequest;
use App\Models\Funnels\Funnel;
use App\Services\Bundles\ShopifyApiException;
use App\Services\Funnels\FunnelDefaults;
use App\Services\Funnels\FunnelSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The Scott design as the default and funnels:apply-scott-design (ticket 08).
 */
class ApplyScottDesignTest extends TestCase
{
    use RefreshDatabase;

    /** The default design before the Scott theme. */
    protected const OLD_DESIGN = [
        'font' => 'inherit', 'image_fit' => 'contain', 'radius' => 8,
        'primary' => '#6691CD', 'accept_bg' => '#6C4A9D', 'accept_text' => '#ffffff',
        'reject_bg' => '#ffffff', 'reject_text' => '#555555', 'sale_price' => '#6C4A9D',
        'compare_price' => '#4b4b4b', 'title_color' => '#4b4b4b', 'text_color' => '#4b4b4b',
        'badge_bg' => '#6691CD', 'badge_text' => '#ffffff', 'card_bg' => '#ffffff',
        'popup_bg' => '#ffffff', 'border_color' => '#e3e3e3', 'custom_css' => '',
    ];

    /**
     * @param  array<string, mixed>  $design  stored as given (no defaults merged in)
     */
    protected function makeFunnel(array $design, string $status = Funnel::INACTIVE, string $shop = 'one.myshopify.com', string $name = 'Funnel'): Funnel
    {
        return Funnel::create([
            'shop_domain' => $shop, 'name' => $name, 'status' => $status,
            'trigger' => ['all' => true], 'placements' => [], 'settings' => ['popup_delay' => 3], 'design' => $design, 'translations' => [],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function stored(Funnel $funnel): array
    {
        return $funnel->fresh()->design;
    }

    protected function expectPublishes(int $times): void
    {
        $this->mock(FunnelSyncService::class, fn ($mock) => $mock->shouldReceive('publishConfig')->times($times));
    }

    public function test_the_scott_design_is_the_default_for_new_funnels(): void
    {
        $design = FunnelDefaults::design();

        $this->assertSame('#0c1b3f', $design['card_bg']);
        $this->assertSame('#0c1b3f', $design['popup_bg']);
        $this->assertSame('#1c2a5e', $design['border_color']);
        $this->assertSame('#4f7cff', $design['primary']);
        $this->assertSame('#4f7cff', $design['accept_bg']);
        $this->assertSame('transparent', $design['reject_bg']);
        $this->assertSame('#cfd6f5', $design['reject_text']);
        $this->assertSame('#ffffff', $design['sale_price']);
        $this->assertSame('#fe38db', $design['compare_price']);
        $this->assertSame('#c7ccd8', $design['title_color']);
        $this->assertSame('#ffffff', $design['text_color']);
        $this->assertSame('transparent', $design['badge_bg']);
        $this->assertSame(8, $design['radius']);
        $this->assertSame('inherit', $design['font']);
        $this->assertSame('contain', $design['image_fit']);
        $this->assertStringContainsString('.zbf-accept { background: linear-gradient(90deg, #4a7ff4 0%, #aa57e7 50%, #e2197d 100%);', $design['custom_css']);
        $this->assertStringContainsString('.zbf-divider span {', $design['custom_css']);
        $this->assertStringContainsString('border-radius: 999px', $design['custom_css']);
        $this->assertStringContainsString('.zbf-variant-select', $design['custom_css']);
    }

    public function test_the_new_default_passes_the_funnel_validation_rules(): void
    {
        $rules = (new FunnelRequest)->rules();
        $design = FunnelDefaults::design();

        $errors = validator(['design' => $design], array_intersect_key($rules, array_flip(array_map(fn ($k) => "design.{$k}", array_keys($design)))))->errors();

        $this->assertSame([], $errors->all());
    }

    public function test_a_funnel_on_the_old_default_design_is_migrated(): void
    {
        $this->expectPublishes(0);
        $funnel = $this->makeFunnel(self::OLD_DESIGN);

        $this->artisan('funnels:apply-scott-design --apply')->assertSuccessful();

        $this->assertSame(FunnelDefaults::design(), $this->stored($funnel));
    }

    public function test_an_empty_or_partial_stored_design_counts_as_the_old_default(): void
    {
        $this->expectPublishes(0);
        $empty = $this->makeFunnel([]);
        $partial = $this->makeFunnel(['primary' => '#6691CD', 'radius' => 8]);

        $this->artisan('funnels:apply-scott-design --apply')->assertSuccessful();

        $this->assertSame(FunnelDefaults::design(), $this->stored($empty));
        $this->assertSame(FunnelDefaults::design(), $this->stored($partial));
    }

    public function test_hex_case_and_a_string_radius_still_match(): void
    {
        $this->expectPublishes(0);
        $funnel = $this->makeFunnel(['primary' => '#6691cd', 'accept_bg' => '#6c4a9d', 'radius' => '8', 'custom_css' => "  \n"]);

        $this->artisan('funnels:apply-scott-design --apply')->assertSuccessful();

        $this->assertSame(FunnelDefaults::design(), $this->stored($funnel));
    }

    public function test_a_funnel_moved_to_the_first_scott_design_is_moved_again(): void
    {
        $this->expectPublishes(0);
        $first = $this->makeFunnel(ApplyScottDesign::SCOTT_V1_DESIGN);
        $reformatted = $this->makeFunnel(['custom_css' => str_replace("\n", "\r\n  ", ApplyScottDesign::SCOTT_V1_DESIGN['custom_css'])] + ApplyScottDesign::SCOTT_V1_DESIGN);
        $edited = $this->makeFunnel(['compare_price' => '#123456'] + ApplyScottDesign::SCOTT_V1_DESIGN);

        $this->artisan('funnels:apply-scott-design --apply')->assertSuccessful();

        $this->assertSame(FunnelDefaults::design(), $this->stored($first));
        $this->assertSame(FunnelDefaults::design(), $this->stored($reformatted));
        $this->assertSame('#123456', $this->stored($edited)['compare_price']);
        $this->assertSame('#0a1233', $this->stored($edited)['card_bg']);
    }

    public function test_a_funnel_with_one_changed_colour_is_skipped_and_keeps_every_value(): void
    {
        $this->expectPublishes(0);
        $funnel = $this->makeFunnel(['primary' => '#ff0000']);

        $this->artisan('funnels:apply-scott-design --apply')->assertSuccessful();

        // Frozen: the full old design with its own change, so a later default change cannot move it.
        $this->assertSame(array_replace(self::OLD_DESIGN, ['primary' => '#ff0000']), $this->stored($funnel));
    }

    public function test_a_changed_radius_or_any_custom_css_is_customised(): void
    {
        $this->expectPublishes(0);
        $radius = $this->makeFunnel(['radius' => 12]);
        $css = $this->makeFunnel(['custom_css' => '.zbf-card { color: red; }']);

        $this->artisan('funnels:apply-scott-design --apply')->assertSuccessful();

        $this->assertSame(12, $this->stored($radius)['radius']);
        $this->assertSame('#6691CD', $this->stored($radius)['primary']);
        $this->assertSame('.zbf-card { color: red; }', $this->stored($css)['custom_css']);
        $this->assertSame('#ffffff', $this->stored($css)['card_bg']);
    }

    public function test_font_and_image_fit_are_kept(): void
    {
        $this->expectPublishes(0);
        $funnel = $this->makeFunnel(['font' => 'system', 'image_fit' => 'cover']);

        $this->artisan('funnels:apply-scott-design --apply')->assertSuccessful();

        $design = $this->stored($funnel);
        $this->assertSame('system', $design['font']);
        $this->assertSame('cover', $design['image_fit']);
        $this->assertSame('#0c1b3f', $design['card_bg']);
    }

    public function test_a_customised_funnel_keeps_working_after_the_default_changes_for_it_to_read(): void
    {
        $this->expectPublishes(0);
        $funnel = $this->makeFunnel(['primary' => '#ff0000']);

        $this->artisan('funnels:apply-scott-design --apply')->assertSuccessful();

        // Read the way the storefront and API read it: stored values, defaults only for missing keys.
        $this->assertSame('#ffffff', FunnelDefaults::merge('design', $funnel->fresh()->design)['card_bg']);
        $this->assertSame('#ff0000', FunnelDefaults::merge('design', $funnel->fresh()->design)['primary']);
    }

    public function test_only_the_design_changes_and_the_updated_time_is_kept(): void
    {
        $this->expectPublishes(0);
        Carbon::setTestNow('2026-01-01 10:00:00');
        $funnel = $this->makeFunnel(self::OLD_DESIGN, Funnel::INACTIVE, 'one.myshopify.com', 'My funnel');

        Carbon::setTestNow('2026-06-01 10:00:00');
        $this->artisan('funnels:apply-scott-design --apply')->assertSuccessful();

        $fresh = $funnel->fresh();
        $this->assertSame('2026-01-01 10:00:00', $fresh->updated_at->toDateTimeString());
        $this->assertSame('My funnel', $fresh->name);
        $this->assertSame(Funnel::INACTIVE, $fresh->status);
        $this->assertSame(['popup_delay' => 3], $fresh->settings);
        Carbon::setTestNow();
    }

    public function test_a_dry_run_changes_and_publishes_nothing(): void
    {
        Http::fake();
        $this->expectPublishes(0);
        $old = $this->makeFunnel(self::OLD_DESIGN, Funnel::ACTIVE, 'one.myshopify.com', 'Old look');
        $partial = $this->makeFunnel(['primary' => '#ff0000']);

        $this->artisan('funnels:apply-scott-design')
            ->expectsOutputToContain('would migrate')
            ->expectsOutputToContain('would freeze design')
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        $this->assertSame(self::OLD_DESIGN, $this->stored($old));
        $this->assertSame(['primary' => '#ff0000'], $this->stored($partial));
        Http::assertNothingSent();
    }

    public function test_the_storefront_config_is_published_once_when_an_active_funnel_changes(): void
    {
        $this->expectPublishes(1);
        $this->makeFunnel(self::OLD_DESIGN, Funnel::ACTIVE);
        $this->makeFunnel(self::OLD_DESIGN, Funnel::ACTIVE);
        $this->makeFunnel(self::OLD_DESIGN, Funnel::INACTIVE);

        $this->artisan('funnels:apply-scott-design --apply')
            ->expectsOutputToContain('3 funnel(s) migrated, 0 skipped')
            ->assertSuccessful();
    }

    public function test_nothing_is_published_when_only_inactive_funnels_change(): void
    {
        $this->expectPublishes(0);
        $this->makeFunnel(self::OLD_DESIGN, Funnel::INACTIVE);
        $this->makeFunnel(['primary' => '#ff0000'], Funnel::ACTIVE);

        $this->artisan('funnels:apply-scott-design --apply')->assertSuccessful();
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->expectPublishes(1);
        $funnel = $this->makeFunnel(self::OLD_DESIGN, Funnel::ACTIVE);

        $this->artisan('funnels:apply-scott-design --apply')->assertSuccessful();
        $after = $this->stored($funnel);

        $this->artisan('funnels:apply-scott-design --apply')
            ->expectsOutputToContain('0 funnel(s) migrated, 1 skipped')
            ->assertSuccessful();

        $this->assertSame($after, $this->stored($funnel));
    }

    public function test_the_shop_option_limits_the_run_to_one_shop(): void
    {
        $this->expectPublishes(0);
        $one = $this->makeFunnel(self::OLD_DESIGN, Funnel::INACTIVE, 'one.myshopify.com');
        $two = $this->makeFunnel(self::OLD_DESIGN, Funnel::INACTIVE, 'two.myshopify.com');

        $this->artisan('funnels:apply-scott-design --apply --shop=two.myshopify.com')->assertSuccessful();

        $this->assertSame(self::OLD_DESIGN, $this->stored($one));
        $this->assertSame(FunnelDefaults::design(), $this->stored($two));
    }

    public function test_deleted_funnels_are_left_alone(): void
    {
        $this->expectPublishes(0);
        $funnel = $this->makeFunnel(self::OLD_DESIGN);
        $funnel->delete();

        $this->artisan('funnels:apply-scott-design --apply')->assertSuccessful();

        $this->assertSame(self::OLD_DESIGN, Funnel::withTrashed()->find($funnel->id)->design);
    }

    public function test_a_failed_publish_is_reported_and_the_saved_designs_stay(): void
    {
        $this->mock(FunnelSyncService::class, fn ($mock) => $mock->shouldReceive('publishConfig')->once()
            ->andThrow(new ShopifyApiException('Could not reach Shopify: timeout')));
        $funnel = $this->makeFunnel(self::OLD_DESIGN, Funnel::ACTIVE);

        $this->artisan('funnels:apply-scott-design --apply')
            ->expectsOutputToContain('Could not reach Shopify')
            ->expectsOutputToContain('funnels:resync')
            ->assertFailed();

        $this->assertSame(FunnelDefaults::design(), $this->stored($funnel));
    }

    public function test_with_no_funnels_it_says_so(): void
    {
        $this->expectPublishes(0);

        $this->artisan('funnels:apply-scott-design --apply')
            ->expectsOutputToContain('No funnels')
            ->assertSuccessful();
    }
}
