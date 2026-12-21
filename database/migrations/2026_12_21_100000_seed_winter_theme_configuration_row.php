<?php

use App\Models\Configuration;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Data-only migration: seeds the admin-editable Winter Theme toggle read by
 * GET /api/v1/theme/winter-status (1 = on, 0 = off).
 */
return new class extends Migration
{
    private const NAME = 'Theme.winter_enabled';

    public function up(): void
    {
        // `configurations` has no schema migration of its own, so fresh test
        // databases may not have it — skip rather than fail.
        if (! Schema::hasTable('configurations')) {
            return;
        }

        Configuration::query()->firstOrCreate(
            ['name' => self::NAME],
            [
                'value' => '0',
                'title' => 'Winter Theme Enabled',
                'description' => 'Mobile app winter theme (snowfall, stars, winter header/tab styling): 1 = on, 0 = off.',
                'input_type' => 'text',
                'editable' => 1,
            ],
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('configurations')) {
            return;
        }

        Configuration::query()->where('name', self::NAME)->delete();
    }
};
