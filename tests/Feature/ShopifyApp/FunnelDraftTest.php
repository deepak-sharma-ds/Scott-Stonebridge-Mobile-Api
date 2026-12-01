<?php

namespace Tests\Feature\ShopifyApp;

use App\Models\Funnels\Funnel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ShopifyApp\Concerns\FakesShopifyCatalog;
use Tests\TestCase;

class FunnelDraftTest extends TestCase
{
    use FakesShopifyCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureBundleApp();
    }

    protected function postDraft(array $body)
    {
        return $this->postJson('/api/shopify-app/funnels/draft', $body, $this->sessionHeaders());
    }

    protected function putDraft(Funnel $funnel, array $body)
    {
        return $this->putJson("/api/shopify-app/funnels/{$funnel->id}/draft", $body, $this->sessionHeaders());
    }

    protected function createDraft(array $body = ['draft_step' => 1]): Funnel
    {
        return Funnel::findOrFail($this->postDraft($body)->assertOk()->json('data.id'));
    }

    public function test_the_defaults_for_a_new_funnel_are_marked_unpublished(): void
    {
        $this->getJson('/api/shopify-app/funnels/defaults', $this->sessionHeaders())
            ->assertOk()
            ->assertJsonPath('published', false)
            ->assertJsonStructure(['trigger', 'placements', 'settings', 'design', 'translations']);
    }

    public function test_first_next_creates_an_inactive_unpublished_draft_without_calling_shopify(): void
    {
        Http::fake();

        $response = $this->postDraft(['trigger' => ['all' => true], 'draft_step' => 2])->assertOk();

        $response->assertJsonPath('data.name', 'Untitled funnel')
            ->assertJsonPath('data.status', 'inactive')
            ->assertJsonPath('data.published', false)
            ->assertJsonPath('data.draft_step', 2)
            ->assertJsonPath('data.trigger.all', true)
            ->assertJsonPath('data.items', []);
        Http::assertNothingSent();
        $this->assertDatabaseHas('funnels', ['id' => $response->json('data.id'), 'status' => 'inactive', 'published_at' => null, 'sync_status' => 'pending']);
    }

    public function test_a_name_is_stored_and_a_sent_status_is_ignored(): void
    {
        Http::fake();

        $this->postDraft(['name' => '  Summer offer ', 'status' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Summer offer')
            ->assertJsonPath('data.status', 'inactive');
    }

    public function test_a_later_next_updates_only_the_sections_it_sends(): void
    {
        $funnel = $this->createDraft(['name' => 'Keep me', 'trigger' => ['all' => true], 'draft_step' => 2]);
        $this->fakeCatalog([$this->variantNode(1, ['sku' => null]), $this->variantNode(2)]);

        $this->putDraft($funnel, ['items' => [$this->offerItem(1), $this->offerItem(2, 1, 'none', 0)], 'draft_step' => 3])
            ->assertOk()
            ->assertJsonPath('data.name', 'Keep me')
            ->assertJsonPath('data.trigger.all', true)
            ->assertJsonPath('data.draft_step', 3)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.title', 'Product 1')
            ->assertJsonPath('data.items.0.sku', null)
            ->assertJsonPath('data.items.1.sku', 'SKU2');

        $this->assertSame(2, $funnel->items()->count());
        Http::assertSent(fn (Request $r) => str_contains($r['query'], 'nodes(ids'));
        Http::assertNotSent(fn (Request $r) => str_contains($r['query'], 'discountAutomatic') || str_contains($r['query'], 'metafieldsSet'));
    }

    public function test_a_section_that_is_sent_replaces_the_stored_one(): void
    {
        $funnel = $this->createDraft(['trigger' => ['all' => true, 'tags' => ['a', 'b']]]);

        $this->putDraft($funnel, ['trigger' => ['tags' => ['c']]])
            ->assertOk()
            ->assertJsonPath('data.trigger.all', false)
            ->assertJsonPath('data.trigger.tags', ['c']);
    }

    public function test_sending_items_again_replaces_all_items(): void
    {
        $funnel = $this->createDraft();
        $this->fakeCatalog([$this->variantNode(1), $this->variantNode(2), $this->variantNode(3)]);

        $this->putDraft($funnel, ['items' => [$this->offerItem(1), $this->offerItem(2)]])->assertOk();
        $this->putDraft($funnel, ['items' => [$this->offerItem(3)]])->assertOk()->assertJsonCount(1, 'data.items');

        $this->assertSame([self::variantId(3)], $funnel->items()->pluck('variant_id')->all());
    }

    public function test_draft_step_never_goes_back_and_an_empty_name_keeps_the_stored_one(): void
    {
        $funnel = $this->createDraft(['name' => 'Keep me', 'draft_step' => 3]);

        $this->putDraft($funnel, ['name' => '   ', 'draft_step' => 1])
            ->assertOk()
            ->assertJsonPath('data.draft_step', 3)
            ->assertJsonPath('data.name', 'Keep me');
    }

    public function test_only_shape_is_validated(): void
    {
        Http::fake();

        $this->postDraft(['draft_step' => 4])->assertStatus(422)->assertJsonValidationErrors('draft_step');
        $this->postDraft(['items' => [['variant_id' => 'not-a-gid', 'quantity' => 1, 'discount_type' => 'none']]])
            ->assertStatus(422)->assertJsonValidationErrors('items.0.variant_id');
        $this->postDraft(['design' => ['primary' => 'red']])->assertStatus(422);
        $this->postDraft(['placements' => ['product_page' => ['enabled' => false], 'cart_page' => ['enabled' => false]]])->assertOk();
        $this->postDraft(['items' => [], 'trigger' => []])->assertOk();
        Http::assertNothingSent();
    }

    public function test_translations_are_stripped_of_markup(): void
    {
        Http::fake();

        $this->postDraft(['translations' => ['title' => '<b>Hello</b>']])
            ->assertOk()
            ->assertJsonPath('data.translations.title', 'Hello');
    }

    public function test_shopify_being_unreachable_fails_the_step_and_stores_nothing(): void
    {
        $funnel = $this->createDraft(['name' => 'Before']);
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $this->putDraft($funnel, ['name' => 'After', 'items' => [$this->offerItem(1)]])
            ->assertStatus(502)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Could not load products from Shopify'));

        $this->assertSame('Before', $funnel->fresh()->name);
        $this->assertSame(0, $funnel->items()->count());
    }

    public function test_a_variant_that_no_longer_exists_fails_the_step_and_keeps_existing_items(): void
    {
        $funnel = $this->createDraft();
        $this->fakeCatalog([$this->variantNode(1)]);
        $this->putDraft($funnel, ['items' => [$this->offerItem(1)]])->assertOk();

        $this->putDraft($funnel, ['name' => 'Renamed', 'items' => [$this->offerItem(1), $this->offerItem(99)]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.1.variant_id');

        $this->assertSame([self::variantId(1)], $funnel->items()->pluck('variant_id')->all());
        $this->assertNotSame('Renamed', $funnel->fresh()->name);
    }

    public function test_a_published_funnel_is_refused_and_left_unchanged(): void
    {
        Http::fake();
        $funnel = $this->createDraft(['name' => 'Live one']);
        $funnel->forceFill(['published_at' => now()])->save();

        $this->putDraft($funnel, ['name' => 'Changed'])->assertStatus(422);

        $this->assertSame('Live one', $funnel->fresh()->name);
    }

    public function test_a_draft_appears_in_the_funnel_list_and_counts(): void
    {
        $this->createDraft();

        $this->getJson('/api/shopify-app/funnels', $this->sessionHeaders())
            ->assertOk()
            ->assertJsonPath('counts.all', 1)
            ->assertJsonPath('counts.inactive', 1)
            ->assertJsonPath('data.0.published', false)
            ->assertJsonPath('data.0.items_count', 0)
            ->assertJsonPath('data.0.draft_step', 1);
    }

    public function test_a_reopened_draft_returns_its_saved_step(): void
    {
        $funnel = $this->createDraft(['draft_step' => 3]);

        $this->getJson("/api/shopify-app/funnels/{$funnel->id}", $this->sessionHeaders())
            ->assertOk()
            ->assertJsonPath('data.draft_step', 3);
    }

    public function test_rename_and_duplicate_work_on_a_draft(): void
    {
        $funnel = $this->createDraft();
        Http::fake();

        $this->postJson("/api/shopify-app/funnels/{$funnel->id}/rename", ['name' => 'Renamed'], $this->sessionHeaders())->assertOk();
        $this->postJson("/api/shopify-app/funnels/{$funnel->id}/duplicate", [], $this->sessionHeaders())
            ->assertOk()
            ->assertJsonPath('data.name', 'Renamed (Copy)');
    }

    public function test_deleting_a_draft_is_local_and_never_calls_shopify(): void
    {
        $funnel = $this->createDraft();
        Http::fake(fn () => throw new ConnectionException('Shopify is down'));

        $this->deleteJson("/api/shopify-app/funnels/{$funnel->id}", [], $this->sessionHeaders())->assertOk();

        $this->assertSoftDeleted('funnels', ['id' => $funnel->id]);
        Http::assertNothingSent();
        $this->assertDatabaseCount('bundle_sync_logs', 0);
    }

    public function test_deleting_a_published_funnel_still_goes_through_shopify(): void
    {
        $funnel = $this->createDraft();
        $funnel->forceFill(['published_at' => now()])->save();
        Http::fake(['*' => Http::response(['data' => []])]);

        $this->deleteJson("/api/shopify-app/funnels/{$funnel->id}", [], $this->sessionHeaders())->assertStatus(502);

        $this->assertNotSoftDeleted('funnels', ['id' => $funnel->id]);
        Http::assertSent(fn () => true);
    }

    public function test_publishing_a_draft_clears_its_draft_step(): void
    {
        $funnel = $this->createDraft(['draft_step' => 3]);

        $funnel->update(['status' => Funnel::ACTIVE]);

        $this->assertNotNull($funnel->fresh()->published_at);
        $this->assertNull($funnel->fresh()->draft_step);
    }

    public function test_draft_endpoints_require_a_shopify_session(): void
    {
        $this->postJson('/api/shopify-app/funnels/draft', [])->assertStatus(401);
    }
}
