<?php

namespace Tests\Feature\Api\V1;

use App\Models\Configuration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WinterThemeStatusTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/theme/winter-status';

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('configurations')) {
            Schema::create('configurations', function (Blueprint $table) {
                $table->id();
                $table->string('name')->unique();
                $table->text('value')->nullable();
                $table->string('title')->nullable();
                $table->string('input_type')->nullable();
                $table->text('description')->nullable();
                $table->text('params')->nullable();
                $table->boolean('editable')->default(1);
                $table->integer('order')->nullable();
                $table->integer('weight')->nullable();
            });
        }

        config()->set('theme_status.winter.default_enabled', false);
    }

    private function setToggle(string $value): void
    {
        Configuration::query()->updateOrCreate(
            ['name' => 'Theme.winter_enabled'],
            ['value' => $value, 'title' => 'Winter Theme Enabled', 'editable' => 1],
        );
    }

    public function test_returns_true_when_winter_theme_is_enabled(): void
    {
        $this->setToggle('1');

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Winter theme status retrieved successfully',
                'data' => ['winter_theme' => true],
            ])
            ->assertJsonStructure([
                'success', 'message', 'data' => ['winter_theme'],
                'meta' => ['correlation_id', 'timestamp', 'version'],
            ]);
    }

    public function test_returns_false_when_winter_theme_is_disabled(): void
    {
        $this->setToggle('0');

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.winter_theme', false);
    }

    public function test_falls_back_to_config_default_when_row_is_missing(): void
    {
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.winter_theme', false);

        config()->set('theme_status.winter.default_enabled', true);

        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.winter_theme', true);
    }

    public function test_falls_back_to_config_default_when_value_is_invalid(): void
    {
        config()->set('theme_status.winter.default_enabled', true);
        $this->setToggle('garbage');

        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.winter_theme', true);
    }

    public function test_accepts_textual_boolean_values(): void
    {
        $this->setToggle('true');
        $this->getJson(self::URL)->assertJsonPath('data.winter_theme', true);

        $this->setToggle('off');
        $this->getJson(self::URL)->assertJsonPath('data.winter_theme', false);
    }

    public function test_is_accessible_without_authentication(): void
    {
        $this->setToggle('1');

        $this->getJson(self::URL)->assertOk();
    }

    public function test_response_is_always_a_strict_boolean(): void
    {
        $this->setToggle('1');

        $this->assertTrue($this->getJson(self::URL)->json('data.winter_theme'));
    }
}
