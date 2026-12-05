# Testing Guide

## Overview

The AI chatbot and sales agent have comprehensive PHPUnit test coverage across Feature tests (full HTTP stack + DB via RefreshDatabase) and Unit tests (service-level, mocked dependencies).

## Test Locations

| Test File | Type | What it covers |
|---|---|---|
| `tests/Feature/Api/V1/AI/ChatSessionTest.php` | Feature | Session start/end lifecycle, ConversationResource shape |
| `tests/Feature/Api/V1/AI/ChatMessageTest.php` | Feature | Message handling, intent routing, product recommendation responses |
| `tests/Feature/Api/V1/AI/StreamingTest.php` | Feature | SSE stream endpoint, chunked response format |
| `tests/Feature/Api/V1/AI/EscalationTest.php` | Feature | Escalation trigger, status update, job dispatch |
| `tests/Feature/Api/V1/AI/LocaleResolutionTest.php` | Feature | All 5 locale priority steps, allow-list clamping, welcome message seeding, Redis cache |
| `tests/Feature/Api/V1/Sales/TriggerTest.php` | Feature | GET trigger show (match/no-match/fired-flag), POST trigger event |
| `tests/Feature/Api/V1/Sales/LeadCaptureTest.php` | Feature | New lead, duplicate detection, invalid email, unknown session |
| `tests/Feature/Api/V1/Sales/UpsellSuggestionsTest.php` | Feature | Upsell array, free-ship gap, cross-sell, empty cart |
| `tests/Feature/Api/V1/Sales/ConversionEventTest.php` | Feature | All event types, revenue attribution on order_placed, assisted conversion |
| `tests/Feature/Api/V1/Sales/KnowledgeFaqTest.php` | Feature | FAQ upsert, auth guard, duplicate update |
| `tests/Unit/Services/Sales/ProactiveTriggerServiceTest.php` | Unit | Priority ordering, shouldFire thresholds, markFired Redis flag |
| `tests/Unit/Services/Sales/LeadCaptureServiceTest.php` | Unit | Email normalisation, race-safe upsert, updateStatus |
| `tests/Unit/Services/Sales/UpsellServiceTest.php` | Unit | getUpsells deduplication, getCrossSells exclusion, getFreeShippingGap per-shop override |
| `tests/Unit/Services/Sales/StoreKnowledgeServiceTest.php` | Unit | syncAll pagination, getKnowledgeForPrompt token cap, upsertFaq re-summarise |
| `tests/Unit/Services/AI/IntentDetectionUpsellRulesTest.php` | Unit | upsell_opportunity and cross_sell_opportunity context priors |
| `tests/Unit/Services/AI/PromptBuilderInjectionTest.php` | Unit | injectUpsellContext, injectStoreKnowledge, injectLocaleRule, 800-token budget guard |

## Running Tests

```bash
# All AI chatbot tests
php artisan test --compact tests/Feature/Api/V1/AI/

# All sales agent tests
php artisan test --compact tests/Feature/Api/V1/Sales/

# All AI + Sales combined
php artisan test --compact --filter='AI|Sales'

# Single test file
php artisan test --compact tests/Feature/Api/V1/AI/LocaleResolutionTest.php

# Single test method
php artisan test --compact --filter=test_shopify_locale_wins_over_everything

# All unit tests
php artisan test --compact tests/Unit/

# Full suite
php artisan test --compact
```

## Test Architecture

### Feature Tests

All feature tests extend `Tests\TestCase` and use:
- `RefreshDatabase` — fresh DB per test class
- `$this->withoutMiddleware(ThrottleRequests::class)` — skip rate limiting
- `Cache::flush()` in `setUp()` — clean Redis state

Factory methods used:
- `ShopSetting::factory()->forShop('demo.myshopify.com')->withLocaleOverride('en')->create()`
- `ShopSetting::factory()->withWelcomeMessages(['en'=>'Hi!','fr'=>'Bonjour!'])->create()`
- `ShopSetting::factory()->withAllowedLocales(['en','fr'])->create()`
- `TriggerRule::factory()->forShop()->active()->create()`
- `AiLead::factory()->forSession($sessionId)->create()`

### Unit Tests

Unit tests in `tests/Unit/` mock external dependencies:
- OpenAI client: mock `AIResponseServiceInterface`
- Shopify clients: mock `StorefrontApiClientInterface` / `AdminApiClientInterface`
- Jobs: use `Queue::fake()` or `Bus::fake()` to assert dispatch without running

Example unit test pattern:
```php
public function test_get_upsells_dedupes_cart_items(): void
{
    $client = $this->createMock(StorefrontApiClientInterface::class);
    $client->method('query')->willReturn([
        'data' => [
            'productRecommendations' => [
                ['id' => 'gid://shopify/Product/existing', ...],  // in cart
                ['id' => 'gid://shopify/Product/new1', ...],
            ]
        ]
    ]);

    $service = new UpsellService($client);
    $results = $service->getUpsells(
        [['product_id' => 'gid://shopify/Product/existing']],
        'demo.myshopify.com'
    );

    // Must not include cart item
    $this->assertCount(1, $results);
    $this->assertSame('gid://shopify/Product/new1', $results[0]->id);
}
```

## Writing New Tests

### Feature test skeleton

```php
<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\AI;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class MyNewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        Cache::flush();
    }

    public function test_something_works(): void
    {
        $response = $this->postJson('/api/v1/ai/chat/start', [
            'shop_domain' => 'demo.myshopify.com',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'active');
    }
}
```

### Gotchas

**Float JSON assertion:** PHP serialises whole floats as integers in JSON (`12.0` → `12`). Use `assertJsonPath('data.free_shipping_gap', 12)` not `12.0`.

**Accept-Language isolation:** Tests that assert locale fallthrough must set `Accept-Language` header explicitly (or empty `''`). Laravel's test client may inject a default header.

**Scopename reservation:** Eloquent `scopeNew` is a PHP reserved word in some contexts. The project uses `scopeStatusNew` on `AiLead`.

**Redis cache bleed:** Always `Cache::flush()` in `setUp()`. The test suite uses `array` cache driver by default (set in `phpunit.xml`), so Redis bleed is isolated to tests that explicitly test Redis via `Cache::store('redis')`.

## Test Configuration

`phpunit.xml` relevant env overrides:
```xml
<env name="CACHE_DRIVER" value="array"/>
<env name="QUEUE_CONNECTION" value="sync"/>
<env name="CHATBOT_ENABLED" value="true"/>
<env name="CHATBOT_FALLBACK_LOCALE" value="en"/>
```

`QUEUE_CONNECTION=sync` makes all dispatched jobs run synchronously during tests — no separate worker needed.
