<?php

namespace App\Contracts\Services;

interface ThemeStatusServiceInterface
{
    /**
     * Whether the winter theme (snowfall, stars, winter header/tab styling) is enabled in the mobile app.
     */
    public function isWinterThemeEnabled(): bool;
}
