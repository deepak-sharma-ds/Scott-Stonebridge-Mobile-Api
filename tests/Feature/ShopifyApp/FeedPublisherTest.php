<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use App\Models\Funnels\FunnelFeedEntry;
use App\Models\Funnels\FunnelFeedTrigger;
use App\Services\Funnels\FeedPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

/**
 * The Storefront Feed tables and publisher (ADR 0033, ticket 03).
 */
class FeedPublisherTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected FeedPublisher $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
        $this->feed = app(FeedPublisher::class);

        Http::fake(['*/admin/api/*/graphql.json' => fn (Request $request) => Http::response(['data' => match (true) {
            str_contains($request['query'] ?? '', 'currentAppInstallation') => ['currentAppInstallation' => ['id' => 'gid://shopify/AppInstallation/1']],
            default => ['metafieldsSet' => ['metafields' => [['id' => 'gid://shopify/Metafield/1']], 'userErrors' => []]],
        }])]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function funnel(array $attributes = [], int $items = 2): Funnel
    {
        $funnel = Funnel::create($attributes + [
            'shop_domain' => self::SHOP, 'name' => 'Funnel', 'status' => Funnel::ACTIVE, 'sync_status' => 'synced',
            'trigger' => ['all' => true], 'placements' => ['product_page' => ['enabled' => true, 'style' => 'inpage']],
            'settings' => ['variant_selection' => 'separate'], 'design' => [], 'translations' => [],
        ]);

        foreach ($items > 0 ? range(1, $items) : [] as $n) {
            $funnel->items()->create([
                'product_id' => "gid://shopify/Product/{$n}", 'variant_id' => self::variantId($n * 10 + 1), 'product_title' => "Product {$n}",
                'variant_title' => 'Default Title', 'price' => 20, 'quantity' => 1, 'discount_type' => 'percentage',
                'discount_value' => 10, 'position' => $n,
            ]);
        }

        return $funnel->load('items');
    }

    /**
     * @return array<int, string>
     */
    protected function triggers(Funnel $funnel, string $kind): array
    {
        return FunnelFeedTrigger::query()->where('funnel_id', $funnel->id)->where('kind', $kind)->orderBy('value')->pluck('value')->all();
    }

    public function test_publishing_creates_one_entry_with_the_funnel_as_the_widget_reads_it(): void
    {
        $funnel = $this->funnel(['trigger' => ['all' => true, 'cart_value' => ['enabled' => true, 'min' => 50]]]);

        $this->feed->publish($funnel);

        $entry = FunnelFeedEntry::query()->where('funnel_id', $funnel->id)->firstOrFail();
        $this->assertSame(self::SHOP, $entry->shop_domain);
        $this->assertSame($funnel->id, $entry->payload['id']);
        $this->assertSame([11, 21], array_column($entry->payload['items'], 'variant_id'));
        $this->assertEquals(50, $entry->payload['trigger']['cart_min']);
        $this->assertTrue($entry->trigger_all);
        $this->assertTrue($entry->has_cart_value);
        $this->assertTrue($entry->product_page);
        $this->assertFalse($entry->cart_page);
        $this->assertNull($entry->live_from);
        $this->assertNull($entry->live_until);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool}>
     */
    public static function popupOnAddCases(): array
    {
        return [
            'an old funnel without the flag' => [['product_page' => ['enabled' => true, 'style' => 'inpage']], false],
            'inpage with the flag off' => [['product_page' => ['enabled' => true, 'style' => 'inpage', 'popup_on_add_to_cart' => false]], false],
            'inpage with the flag on' => [['product_page' => ['enabled' => true, 'style' => 'inpage', 'popup_on_add_to_cart' => true]], true],
            'popup style ignores the flag' => [['product_page' => ['enabled' => true, 'style' => 'popup', 'popup_on_add_to_cart' => true]], false],
            'product page off ignores the flag' => [['product_page' => ['enabled' => false, 'style' => 'inpage', 'popup_on_add_to_cart' => true], 'cart_page' => ['enabled' => true]], false],
            'cart page only' => [['product_page' => ['enabled' => false], 'cart_page' => ['enabled' => true]], false],
        ];
    }

    /**
     * @dataProvider popupOnAddCases
     *
     * @param  array<string, mixed>  $placements
     */
    public function test_the_feed_says_when_an_inpage_offer_also_opens_a_popup_on_add_to_cart(array $placements, bool $expected): void
    {
        $funnel = $this->funnel(['placements' => $placements]);

        $this->feed->publish($funnel);

        $payload = FunnelFeedEntry::query()->where('funnel_id', $funnel->id)->firstOrFail()->payload;
        $this->assertSame($expected, $payload['popup_on_add']);
        $this->assertSame($placements['product_page']['enabled'] ?? false ? ($placements['product_page']['style'] ?? 'inpage') : null, $payload['product_page']);
    }

    public function test_the_triggers_are_indexed_by_product_collection_and_lower_cased_tag(): void
    {
        $funnel = $this->funnel(['trigger' => [
            'all' => false,
            'products' => [['id' => 'gid://shopify/Product/100'], ['id' => 'gid://shopify/Product/100'], ['id' => 'gid://shopify/Product/200']],
            'collections' => [['id' => 'gid://shopify/Collection/7']],
            'tags' => ['Crystal', 'crystal', 'New Arrival'],
        ]]);

        $this->feed->publish($funnel);

        $this->assertSame(['100', '200'], $this->triggers($funnel, 'product'));
        $this->assertSame(['7'], $this->triggers($funnel, 'collection'));
        $this->assertEqualsCanonicalizing(
            [FunnelFeedTrigger::tagValue('crystal'), FunnelFeedTrigger::tagValue('new arrival')],
            $this->triggers($funnel, 'tag'),
        );
        $this->assertSame(FunnelFeedTrigger::tagValue('CRYSTAL'), FunnelFeedTrigger::tagValue('crystal'));
        $this->assertFalse(FunnelFeedEntry::query()->where('funnel_id', $funnel->id)->value('trigger_all'));
    }

    public function test_publishing_again_replaces_the_entry_and_leaves_no_old_triggers(): void
    {
        $funnel = $this->funnel(['trigger' => ['all' => false, 'products' => [['id' => 'gid://shopify/Product/100']], 'tags' => ['a']]]);
        $this->feed->publish($funnel);

        $funnel->update(['name' => 'Renamed', 'trigger' => ['all' => false, 'collections' => [['id' => 'gid://shopify/Collection/9']]]]);
        $this->feed->publish($funnel->fresh('items'));

        $this->assertSame(1, FunnelFeedEntry::query()->count());
        $this->assertSame('Renamed', FunnelFeedEntry::query()->firstOrFail()->payload['name']);
        $this->assertSame([], $this->triggers($funnel, 'product'));
        $this->assertSame([], $this->triggers($funnel, 'tag'));
        $this->assertSame(['9'], $this->triggers($funnel, 'collection'));
    }

    public function test_the_schedule_is_stored_in_the_application_time_zone(): void
    {
        $funnel = $this->funnel(['settings' => ['variant_selection' => 'separate', 'starts_at' => '2027-07-01T09:00:00+00:00', 'ends_at' => '2027-07-02T09:00:00+00:00']]);

        $this->feed->publish($funnel);

        $entry = FunnelFeedEntry::query()->firstOrFail();
        $this->assertTrue($entry->live_from->equalTo('2027-07-01T09:00:00+00:00'));
        $this->assertTrue($entry->live_until->equalTo('2027-07-02T09:00:00+00:00'));

        // The value in the database is what now() compares against: the application's wall clock, not UTC.
        $this->assertSame(
            Carbon::parse('2027-07-01T09:00:00+00:00')->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
            FunnelFeedEntry::query()->toBase()->value('live_from'),
        );
    }

    public function test_unpublishing_removes_the_entry_and_its_triggers_and_is_safe_to_repeat(): void
    {
        $funnel = $this->funnel(['trigger' => ['all' => false, 'tags' => ['a']]]);
        $other = $this->funnel(['trigger' => ['all' => false, 'tags' => ['a']]]);
        $this->feed->publish($funnel);
        $this->feed->publish($other);

        $this->feed->unpublish($funnel);
        $this->feed->unpublish($funnel->id);

        $this->assertSame([$other->id], FunnelFeedEntry::query()->pluck('funnel_id')->all());
        $this->assertSame([], $this->triggers($funnel, 'tag'));
        $this->assertCount(1, $this->triggers($other, 'tag'));
    }

    public function test_only_an_active_funnel_with_offer_items_is_publishable_and_a_funnel_without_a_discount_is(): void
    {
        $this->assertTrue($this->feed->isPublishable($this->funnel()));
        $this->assertFalse($this->feed->isPublishable($this->funnel(['status' => Funnel::INACTIVE])));
        $this->assertFalse($this->feed->isPublishable($this->funnel([], 0)));

        $noDiscount = $this->funnel();
        $noDiscount->items()->update(['discount_type' => 'none', 'discount_value' => 0]);
        $this->assertTrue($this->feed->isPublishable($noDiscount->fresh('items')));
    }

    public function test_touching_writes_the_feed_version_and_the_published_count(): void
    {
        $this->feed->publish($this->funnel());
        $this->feed->publish($this->funnel());

        $this->feed->touch();

        $sent = Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsSet'))->last()[0];
        $metafield = $sent['variables']['metafields'][0];
        $this->assertSame('gid://shopify/AppInstallation/1', $metafield['ownerId']);
        $this->assertSame('zymox_funnels', $metafield['namespace']);
        $this->assertSame('feed', $metafield['key']);
        $this->assertSame('json', $metafield['type']);

        $value = json_decode($metafield['value'], true);
        $this->assertSame(2, $value['n']);
        $this->assertMatchesRegularExpression('/^\d{13}$/', $value['v']);
        $this->assertSame($value['v'], $this->feed->version());
    }

    public function test_every_touch_changes_the_version(): void
    {
        $this->feed->touch();
        $first = $this->feed->version();

        usleep(3000);
        $this->feed->touch();

        $this->assertNotSame($first, $this->feed->version());
    }

    public function test_the_version_is_made_when_none_is_known(): void
    {
        Cache::flush();

        $version = $this->feed->version();

        $this->assertMatchesRegularExpression('/^\d{13}$/', $version);
        $this->assertSame($version, $this->feed->version());
    }

    public function test_refreshing_rebuilds_existing_entries_and_drops_those_that_no_longer_belong(): void
    {
        $kept = $this->funnel(['name' => 'Kept']);
        $paused = $this->funnel(['name' => 'Paused']);
        $unpublished = $this->funnel(['name' => 'Never published']);
        $this->feed->publish($kept);
        $this->feed->publish($paused);

        $kept->update(['name' => 'Kept renamed', 'design' => ['primary' => '#123456']]);
        $paused->update(['status' => Funnel::INACTIVE]);

        $this->assertSame(2, $this->feed->refreshAll());

        $this->assertSame([$kept->id], FunnelFeedEntry::query()->pluck('funnel_id')->all());
        $entry = FunnelFeedEntry::query()->firstOrFail();
        $this->assertSame('Kept renamed', $entry->payload['name']);
        $this->assertSame('#123456', $entry->payload['design']['primary']);
        $this->assertFalse(FunnelFeedEntry::query()->where('funnel_id', $unpublished->id)->exists());
        $this->assertSame(1, Http::recorded(fn (Request $r) => str_contains($r['query'] ?? '', 'metafieldsSet'))->count());
    }

    public function test_refreshing_with_nothing_published_writes_nothing(): void
    {
        $this->funnel();

        $this->assertSame(0, $this->feed->refreshAll());

        Http::assertNothingSent();
    }

    public function test_refreshing_can_be_limited_to_one_shop(): void
    {
        $here = $this->funnel();
        $elsewhere = $this->funnel(['shop_domain' => 'other.myshopify.com']);
        $this->feed->publish($here);
        $this->feed->publish($elsewhere);
        $here->update(['name' => 'Here renamed']);
        $elsewhere->update(['name' => 'Elsewhere renamed']);

        $this->assertSame(1, $this->feed->refreshAll(self::SHOP));

        $names = FunnelFeedEntry::query()->orderBy('funnel_id')->get()->pluck('payload.name')->all();
        $this->assertSame(['Here renamed', 'Funnel'], $names);
    }

    public function test_deleting_a_funnel_for_good_removes_its_entry_and_triggers(): void
    {
        $funnel = $this->funnel(['trigger' => ['all' => false, 'tags' => ['a']]]);
        $this->feed->publish($funnel);

        $funnel->forceDelete();

        $this->assertSame(0, FunnelFeedEntry::query()->count());
        $this->assertSame(0, FunnelFeedTrigger::query()->count());
    }
}
