<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Winter Theme
    |--------------------------------------------------------------------------
    |
    | Drives GET /api/v1/theme/winter-status. The admin-editable Configuration
    | row named by `configuration_key` (1 = on, 0 = off) takes precedence;
    | `default_enabled` is used when that row does not exist.
    |
    */

    'winter' => [
        'configuration_key' => 'Theme.winter_enabled',
        'default_enabled' => env('THEME_WINTER_ENABLED', false),
    ],

];
