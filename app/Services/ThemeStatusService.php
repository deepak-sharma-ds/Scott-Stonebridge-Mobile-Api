<?php

namespace App\Services;

use App\Contracts\Services\ThemeStatusServiceInterface;
use App\Models\Configuration;
use App\Services\Base\BaseService;
use Illuminate\Support\Facades\Schema;

/**
 * Theme Status Service
 *
 * Resolves the seasonal (winter) theme toggle consumed by the mobile app.
 */
class ThemeStatusService extends BaseService implements ThemeStatusServiceInterface
{
    /**
     * {@inheritDoc}
     */
    public function isWinterThemeEnabled(): bool
    {
        $default = (bool) config('theme_status.winter.default_enabled', false);

        if (! Schema::hasTable('configurations')) {
            return $default;
        }

        $value = Configuration::query()
            ->where('name', config('theme_status.winter.configuration_key'))
            ->value('value');

        if ($value === null) {
            return $default;
        }

        $enabled = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $enabled ?? $default;
    }
}
