<?php

/*
|--------------------------------------------------------------------------
| Predefined Product Bundles (Scott Bundle App)
|--------------------------------------------------------------------------
|
| Credentials for the "Scott Bundles" Shopify app (Dev Dashboard app).
| Token resolution order (see ShopifyBundleCredentials):
|   1. BUNDLE_STORE_ID          -> use a record from the `stores` table
|   2. BUNDLE_ADMIN_ACCESS_TOKEN -> static Admin API token
|   3. BUNDLE_APP_CLIENT_ID + BUNDLE_APP_CLIENT_SECRET -> client credentials
|      grant (token is fetched and cached for ~24h)
|
*/

return [

    'store_id' => env('BUNDLE_STORE_ID'),

    'shop_domain' => env('BUNDLE_SHOP_DOMAIN'),

    'client_id' => env('BUNDLE_APP_CLIENT_ID'),

    'client_secret' => env('BUNDLE_APP_CLIENT_SECRET'),

    'access_token' => env('BUNDLE_ADMIN_ACCESS_TOKEN'),

    'api_version' => env('BUNDLE_SHOPIFY_API_VERSION', '2026-07'),

    // Tag + product type applied to every bundle parent product created by the app.
    'product_tag' => 'scott-bundle',
    'product_type' => 'Bundle',

    // Product metafield read by the theme app extension block.
    'metafield_namespace' => 'scott_bundle',
    'metafield_key' => 'config',

    // Online Store publication. Leave empty to auto-detect by name.
    'publication_id' => env('BUNDLE_PUBLICATION_ID'),
    'publication_name' => env('BUNDLE_PUBLICATION_NAME', 'Online Store'),

    'map' => [
        // Block saving/activating a bundle priced below the summed component MAP.
        'enforce' => (bool) env('BUNDLE_MAP_ENFORCE', true),
        // Block when a component SKU has no MAP price on file.
        'require_all_skus' => (bool) env('BUNDLE_MAP_REQUIRE_ALL', false),
    ],

    /*
    | How bundle funnel discounts are applied at checkout:
    |  - function: the app's Shopify Discount Function (extensions/bundle-discount). The discount applies only
    |    when every product of the bundle is in the cart, added as the bundle. Custom apps can run Functions on
    |    Shopify Plus (and development stores).
    |  - native:   Shopify basic automatic discounts, one per discount value. Works on every plan, but applies
    |    whenever enough of the discounted products are in the cart, even without the rest of the bundle.
    |  - shared:   (ADR 0032, being built, not usable yet) at most four shared Function discounts read every
    |    funnel's Variant Rules from metafields on the offer variants, so the number of active funnels no longer
    |    counts against Shopify's 25 automatic discounts. Set only at the cutover; removed with the old modes.
    */
    'discount_mode' => env('BUNDLE_DISCOUNT_MODE', 'function'),
    'discount_function_handle' => env('BUNDLE_DISCOUNT_FUNCTION', 'bundle-discount'),
    // Shopify's limit of active automatic discounts per store (all apps and the merchant together).
    'automatic_discount_limit' => 25,

    /*
    | Bundle funnels (ADR 0031):
    |  - max_products:      most distinct products (Offer Products) in one funnel.
    |  - max_items:         most variants (Offer Items) in one funnel, all products together.
    |  - variant_selection: how new funnels show a product's variants: `dropdown` (one line per product, the
    |    shopper picks a variant) or `separate` (one line per variant). Keep `separate` until the storefront
    |    widget and the Discount Function builds that understand the dropdown are live. Always `separate`
    |    when the discount mode is not `function`.
    | Run `php artisan config:cache` and `queue:restart` after changing these.
    */
    'funnel' => [
        'max_products' => (int) env('BUNDLE_FUNNEL_MAX_PRODUCTS', 20),
        'max_items' => (int) env('BUNDLE_FUNNEL_MAX_ITEMS', 100),
        'variant_selection' => env('BUNDLE_FUNNEL_VARIANT_SELECTION', 'separate'),
        // The most bytes of the bundle Discount Function's config (a metafield). Shopify does not pass a larger value to the Function.
        'function_config_max_bytes' => (int) env('BUNDLE_FUNNEL_FUNCTION_CONFIG_MAX_BYTES', 10000),
        // Shared discount mode: the most bytes of one variant's Variant Rules (they all count toward the Function's 128 kB
        // input). Capped at 10000 in code: Shopify does not pass a larger metafield value to the Function.
        'variant_rules_max_bytes' => (int) env('BUNDLE_FUNNEL_VARIANT_RULES_MAX_BYTES', 4000),
        // Shared discount mode: the queue connection that writes a funnel's Variant Rules to Shopify. `sync` runs it inside
        // the request (under the per-shop lock), so a failure reaches the admin as before. Use a queue connection
        // (for example `database`) only when the admin refreshes the funnel's sync status, because a save then returns first.
        'rule_sync_connection' => env('BUNDLE_RULE_SYNC_CONNECTION', 'sync'),
        // Seconds a rule sync waits for another one of the same shop to finish before it gives up.
        'rule_sync_lock_wait' => (int) env('BUNDLE_RULE_SYNC_LOCK_WAIT', 60),
    ],

    /*
    | Storefront feed (ADR 0033): the proxy endpoint that serves the funnels of a page to the widget.
    |  - rate_limit_per_minute: requests per shopper address per minute (the browser keeps its answer per session).
    |  - max_body_bytes:       the largest request body accepted.
    |  - warn_matches:         log a warning when more funnels than this match one page.
    |  - warn_bytes:           log when a response is larger than this.
    */
    'feed' => [
        'rate_limit_per_minute' => (int) env('BUNDLE_FEED_RATE_LIMIT', 300),
        // The mobile API (public, no signature): requests per minute per address, and how long a product's tags and collections are kept.
        'mobile_rate_limit_per_minute' => (int) env('BUNDLE_OFFERS_RATE_LIMIT', 120),
        'context_cache_seconds' => 300,
        // How long the shop-to-buyer currency rate is kept, per currency pair.
        'rate_cache_seconds' => 3600,
        // How long an exact bundle price (a Shopify quote cart) is reused for the same funnel, variants, quantities and market.
        'quote_cache_seconds' => 60,
        'max_body_bytes' => 65536,
        'warn_matches' => 25,
        'warn_bytes' => 200000,
    ],

    'limits' => [
        'max_components' => 30,
        'max_quantity' => 99,
    ],

];
