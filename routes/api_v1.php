<?php

use App\Http\Controllers\Api\V1\AI\ChatController as AIChatController;
use App\Http\Controllers\Api\V1\AI\CustomerOAuthController as AICustomerOAuthController;
use App\Http\Controllers\Api\V1\AI\StreamController as AIStreamController;
use App\Http\Controllers\Api\V1\AppVersionController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BundleOfferController;
use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\ContactController;
use App\Http\Controllers\Api\V1\ContentController;
use App\Http\Controllers\Api\V1\FreeReadingController;
use App\Http\Controllers\Api\V1\HomeController;
use App\Http\Controllers\Api\V1\NavigationController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\Push\DeviceTokenController;
use App\Http\Controllers\Api\V1\Push\NotificationController;
use App\Http\Controllers\Api\V1\ReadingImageUploadController;
use App\Http\Controllers\Api\V1\ReadingProductQuestionsController;
use App\Http\Controllers\Api\V1\Sales\ConversionEventController as AIConversionEventController;
use App\Http\Controllers\Api\V1\Sales\KnowledgeController as AIKnowledgeController;
use App\Http\Controllers\Api\V1\Sales\LeadController as AILeadController;
use App\Http\Controllers\Api\V1\Sales\TriggerController as AITriggerController;
use App\Http\Controllers\Api\V1\Sales\UpsellController as AIUpsellController;
use App\Http\Controllers\Api\V1\ShopController;
use App\Http\Controllers\Api\V1\ThemeController;
use App\Http\Controllers\Api\V1\ThemeStatusController;
use App\Http\Controllers\Api\V1\WishlistController;
use Illuminate\Support\Facades\Route;

/**
 * API Version 1 Routes
 *
 * This file contains all v1 API routes for the mobile application.
 * All routes are prefixed with /api/v1/
 *
 * Middleware Stack:
 * - correlation.id: Adds correlation ID for request tracking
 * - currency: Handles currency context from request
 * - api.logging: Logs all API requests and responses
 * - rate.limit: Rate limiting per IP/user
 * - shopify.auth: Authentication for protected routes (applied per route group)
 */
Route::prefix('v1')->middleware([
    'correlation.id',
    'currency',
    'api.logging',
    'rate.limit',
])->group(function () {

    // ============================================
    // Public Routes (No Authentication Required)
    // ============================================

    /**
     * Product Routes
     *
     * GET /api/v1/products - List all products with pagination
     * GET /api/v1/products/search - Search products
     * GET /api/v1/products/{handle} - Get product details by handle
     * GET /api/v1/products/featured - Get featured products
     * POST /api/v1/products/featured - Get featured products (backward compatibility)
     * POST /api/v1/products/related - Get related products by Shopify product ID
     */
    Route::prefix('products')->group(function () {
        Route::get('/', [ProductController::class, 'index'])->name('api.v1.products.index');
        Route::get('/search', [ProductController::class, 'search'])->name('api.v1.products.search');
        Route::get('/featured', [ProductController::class, 'indexFeatured'])->name('api.v1.products.featured');
        Route::post('/featured', [ProductController::class, 'indexFeatured'])->name('api.v1.products.featured.post');
        Route::post('/related', [ProductController::class, 'related'])->name('api.v1.products.related');
        Route::get('/{handle}', [ProductController::class, 'show'])->name('api.v1.products.show');
    });

    /**
     * Collection Routes
     *
     * GET /api/v1/collections - List all collections
     * POST /api/v1/collections - List all collections (backward compatibility)
     * GET /api/v1/collections/{handle}/products - Get products by collection
     * POST /api/v1/collections/products - Get products by collection (backward compatibility)
     */
    Route::prefix('collections')->group(function () {
        Route::get('/', [ProductController::class, 'indexCollections'])->name('api.v1.collections.index');
        Route::post('/', [ProductController::class, 'indexCollections'])->name('api.v1.collections.index.post');
        Route::get('/{handle}/products', [ProductController::class, 'showCollectionProducts'])->name('api.v1.collections.products');
        Route::post('/products', [ProductController::class, 'showCollectionProducts'])->name('api.v1.collections.products.post');
    });

    /**
     * Authentication Routes
     *
     * POST /api/v1/auth/login - Customer login
     * POST /api/v1/auth/register - Customer registration
     * POST /api/v1/auth/forgot-password - Request password reset
     * POST /api/v1/auth/reset-password - Confirm password reset
     */
    Route::prefix('auth')->group(function () {
        Route::post('/login', [AuthController::class, 'login'])->name('api.v1.auth.login');
        Route::post('/register', [AuthController::class, 'register'])->name('api.v1.auth.register');
        Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->name('api.v1.auth.forgot-password');
        Route::post('/reset-password', [AuthController::class, 'resetPassword'])->name('api.v1.auth.reset-password');

        // Protected auth routes
        Route::middleware(['shopify.auth'])->group(function () {
            Route::get('/me', [AuthController::class, 'me'])->name('api.v1.auth.me');
            Route::post('/logout', [AuthController::class, 'logout'])->name('api.v1.auth.logout');

            Route::post('/suspend', [AuthController::class, 'suspend'])->name('api.v1.auth.suspend');
        });
    });

    /**
     * Cart Routes (Guest and Authenticated)
     *
     * POST /api/v1/cart - Create a new cart
     * GET /api/v1/cart/{cartId} - Get cart details
     * POST /api/v1/cart/items/add - Add item to cart (cartId in body)
     * PUT /api/v1/cart/items/update - Update cart item (cartId and lineId in body)
     * DELETE /api/v1/cart/items/remove - Remove cart item (cartId and lineId in body)
     * PUT /api/v1/cart/buyer - Update buyer identity (authenticated, cartId in body)
     */
    Route::prefix('cart')->group(function () {
        Route::post('/', [CartController::class, 'store'])->name('api.v1.cart.store');
        Route::get('/details', [CartController::class, 'show'])
            ->name('api.v1.cart.show');
        Route::post('/items/add', [CartController::class, 'addItem'])->name('api.v1.cart.addItem');
        Route::put('/items/update', [CartController::class, 'updateItem'])->name('api.v1.cart.updateItem');
        Route::delete('/items/remove', [CartController::class, 'removeItem'])->name('api.v1.cart.removeItem');

        // Protected cart routes
        Route::middleware(['shopify.auth'])->group(function () {
            Route::put('/buyer', [CartController::class, 'updateBuyerIdentity'])
                ->name('api.v1.cart.updateBuyer');
        });
    });

    /**
     * Bundle Offer Routes (Public, guest and authenticated)
     *
     * POST /api/v1/bundle-offers - Funnels and live stock for a product page or the cart
     * POST /api/v1/bundle-offers/quote - The exact price of a chosen bundle in the shopper's currency
     * POST /api/v1/bundle-offers/events - Funnel events (impression, accept, reject, checkout)
     */
    Route::prefix('bundle-offers')->middleware('throttle:bundle-offers')->group(function () {
        Route::post('/', [BundleOfferController::class, 'offers'])->name('api.v1.bundle-offers.index');
        Route::post('/quote', [BundleOfferController::class, 'quote'])->name('api.v1.bundle-offers.quote');
        Route::post('/events', [BundleOfferController::class, 'events'])->name('api.v1.bundle-offers.events');
    });

    /**
     * Content/CMS Routes (Public)
     *
     * GET /api/v1/pages/{handle} - Get page by handle
     * POST /api/v1/pages/details - Get page details (backward compatibility)
     * GET /api/v1/policies/{type} - Get policy page by type
     * POST /api/v1/policies/details - Get policy details (backward compatibility)
     * GET /api/v1/blogs - List all blogs
     * POST /api/v1/blogs/details - List blogs (backward compatibility)
     * GET /api/v1/blogs/{blogHandle}/articles - List articles in a blog
     * GET /api/v1/blogs/{blogHandle}/articles/{articleHandle} - Get article details
     * POST /api/v1/blogs/article - Get article details (backward compatibility)
     * POST /api/v1/resolve - Resolve URL to resource type
     */
    Route::prefix('pages')->group(function () {
        Route::get('/{handle}', [ContentController::class, 'showPage'])->name('api.v1.pages.show');
        Route::post('/details', [ContentController::class, 'showPage'])->name('api.v1.pages.details');
    });

    Route::prefix('policies')->group(function () {
        Route::get('/{type}', [ContentController::class, 'showPolicy'])->name('api.v1.policies.show');
        Route::post('/details', [ContentController::class, 'showPolicy'])->name('api.v1.policies.details');
    });

    Route::prefix('blogs')->group(function () {
        Route::get('/', [ContentController::class, 'indexBlogs'])->name('api.v1.blogs.index');
        Route::post('/details', [ContentController::class, 'indexBlogs'])->name('api.v1.blogs.details');
        Route::get('/{blogHandle}/articles', [ContentController::class, 'indexArticles'])->name('api.v1.blogs.articles.index');
        Route::get('/{blogHandle}/articles/{articleHandle}', [ContentController::class, 'showArticle'])->name('api.v1.blogs.articles.show');
        Route::post('/article', [ContentController::class, 'showArticle'])->name('api.v1.blogs.article');
    });

    Route::prefix('media')->group(function () {
        Route::post('/image', [ContentController::class, 'showMediaImage'])->name('api.v1.media.image');
    });

    Route::post('/resolve', [ContentController::class, 'resolve'])->name('api.v1.resolve');

    /**
     * Contact Route (Public with stricter rate limiting)
     *
     * POST /api/v1/contact - Submit contact form
     */
    Route::post('/contact', [ContactController::class, 'store'])->name('api.v1.contact.store');

    /**
     * Free Email Reading Route (Public lead-capture form)
     *
     * POST /api/v1/free-reading - Submit the free email reading form
     */
    Route::post('/free-reading', [FreeReadingController::class, 'store'])->name('api.v1.free-reading.store');

    /**
     * Reading Product Checkout Questions (Public — checkout extension consumes this)
     *
     * GET /api/v1/reading-products/{shopify_product_id}/questions - Question
     *     schema for a Checkout-Registered reading product. Unauthenticated
     *     by design (checkout-extension client code cannot hold a real
     *     secret — see ADR 0019); protected by rate-limiting only.
     */
    Route::get('/reading-products/{shopify_product_id}/questions', [ReadingProductQuestionsController::class, 'show'])
        ->middleware('throttle:reading-checkout-questions')
        ->where('shopify_product_id', '[0-9]+')
        ->name('api.v1.reading-products.questions');

    /**
     * POST /api/v1/reading-uploads - the single image for an "image" question
     * slot (checkout extension). Public and throttled; the file is validated
     * and re-encoded server-side.
     */
    Route::post('/reading-uploads', [ReadingImageUploadController::class, 'store'])
        ->middleware('throttle:reading-image-upload')
        ->name('api.v1.reading-uploads.store');

    /**
     * POST /api/v1/reading-uploads/discard - deletes an earlier, still unclaimed
     * image after the customer replaced it (checkout extension).
     */
    Route::post('/reading-uploads/discard', [ReadingImageUploadController::class, 'discard'])
        ->middleware('throttle:reading-image-upload')
        ->name('api.v1.reading-uploads.discard');

    /**
     * Shop & Currency Routes (Public - Guest Friendly)
     *
     * GET /api/v1/shop/currencies - Get supported currencies
     * GET /api/v1/shop/markets - Get shop markets and regional settings
     */
    Route::prefix('shop')->group(function () {
        Route::get('/currencies', [ShopController::class, 'currencies'])->name('api.v1.shop.currencies');
        Route::get('/markets', [ShopController::class, 'markets'])->name('api.v1.shop.markets');
    });

    /**
     * Theme Routes (Public - Guest Friendly)
     *
     * GET /api/v1/theme/active - Get active theme information
     * GET /api/v1/theme/winter-status - Get winter theme on/off status for the mobile app
     * GET /api/v1/theme/templates/{handle} - Get specific template by handle
     * GET /api/v1/theme/templates/by-type - Get template by type and optional suffix
     * GET /api/v1/theme/templates/json - Get template JSON by name
     * GET /api/v1/theme/templates/html - Get rendered HTML for a page
     */
    Route::prefix('theme')->group(function () {
        Route::get('/active', [ThemeController::class, 'getActiveTheme'])->name('api.v1.theme.active');
        Route::get('/winter-status', [ThemeStatusController::class, 'winterStatus'])->name('api.v1.theme.winter-status');
        Route::get('/templates/json', [ThemeController::class, 'getTemplateJson'])->name('api.v1.theme.templates.json');
        Route::get('/templates/html', [ThemeController::class, 'getRenderedHtml'])->name('api.v1.theme.templates.html');
        Route::get('/templates/by-type', [ThemeController::class, 'getByType'])->name('api.v1.theme.templates.by-type');
        Route::get('/templates/{handle}', [ThemeController::class, 'show'])->name('api.v1.theme.templates.show');
    });

    /**
     * Home Routes (Public - Guest Friendly)
     *
     * GET /api/v1/home - Get home page data (no auth required)
     * POST /api/v1/home/subscribe - Subscribe to newsletter (optional auth)
     */
    Route::prefix('home')->group(function () {
        Route::get('/', [HomeController::class, 'index'])->name('api.v1.home.index');
        Route::post('/subscribe', [HomeController::class, 'subscribe'])->name('api.v1.home.subscribe');
    });

    /**
     * Navigation Routes (Public - Guest Friendly)
     *
     * GET /api/v1/navigation/{handle} - Get menu by handle (e.g., 'main-menu', 'footer')
     */
    Route::prefix('navigation')->group(function () {
        Route::get('/{handle}', [NavigationController::class, 'show'])->name('api.v1.navigation.show');
    });

    /**
     * App Version & Update Routes (Public - Startup Update Check)
     *
     * GET /api/v1/app/version - Check mobile app version and compulsory update status
     */
    Route::prefix('app')->group(function () {
        Route::get('/version', [AppVersionController::class, 'show'])->name('api.v1.app.version');
    });

    /**
     * AI Chatbot Routes (Public — guests allowed; customer Bearer token is
     * optional and consumed by the orchestrator when present.)
     *
     * POST /api/v1/ai/chat/start             - Start a chat session
     * POST /api/v1/ai/chat/message           - Non-streamed message turn
     * GET  /api/v1/ai/chat/stream/{session}  - SSE streaming reply
     * GET  /api/v1/ai/chat/history/{session} - Conversation history
     * POST /api/v1/ai/chat/end               - End session + dispatch summary job
     * POST /api/v1/ai/chat/escalate          - Trigger human handoff
     */
    Route::prefix('ai/chat')->name('api.v1.ai.chat.')->group(function () {
        Route::post('/start', [AIChatController::class, 'start'])
            ->middleware('throttle:ai-chat-message')
            ->name('start');

        Route::post('/message', [AIChatController::class, 'message'])
            ->middleware('throttle:ai-chat-message')
            ->name('message');

        // SSE stream. POST (not GET) because the request body carries the full
        // context payload — frontend should consume via fetch + ReadableStream,
        // not the legacy EventSource API which is GET-only.
        Route::post('/stream/{session}', [AIStreamController::class, 'stream'])
            ->middleware('throttle:ai-chat-stream')
            ->name('stream');

        Route::get('/history/{session}', [AIChatController::class, 'history'])
            ->name('history');

        Route::post('/end', [AIChatController::class, 'end'])
            ->middleware('throttle:ai-chat-message')
            ->name('end');

        Route::post('/escalate', [AIChatController::class, 'escalate'])
            ->middleware('throttle:ai-chat-message')
            ->name('escalate');

        Route::post('/sync-settings', [AIChatController::class, 'syncWidgetSettings'])
            ->middleware('throttle:ai-chat-message')
            ->name('sync-settings');
    });

    /**
     * AI Widget Configuration & Settings Sync
     *
     * POST /api/v1/ai/widget/sync - Synchronize storefront theme settings to shop_settings
     */
    Route::prefix('ai/widget')->name('api.v1.ai.widget.')->group(function () {
        Route::post('/sync', [AIChatController::class, 'syncWidgetSettings'])
            ->middleware('throttle:ai-chat-message')
            ->name('sync');
    });

    /**
     * AI Sales Agent — Proactive Trigger Routes (Phase 2 / Phase A)
     *
     * GET  /api/v1/ai/triggers/{shop_domain} - Fetch top active rule for page
     * POST /api/v1/ai/triggers/event         - Record open/dismiss (Step 2)
     */
    Route::prefix('ai/triggers')->name('api.v1.ai.triggers.')->group(function () {
        Route::get('/{shop_domain}', [AITriggerController::class, 'show'])
            ->middleware('throttle:ai-triggers')
            ->where('shop_domain', '[A-Za-z0-9\.\-]+')
            ->name('show');

        Route::post('/event', [AITriggerController::class, 'recordEvent'])
            ->middleware('throttle:ai-triggers-event')
            ->name('event');
    });

    /**
     * AI Sales Agent — Lead Capture Routes (Phase 2 / Phase B)
     *
     * POST /api/v1/ai/leads/capture - Persist email + cart snapshot, returns
     *                                 idempotent {captured:true} or
     *                                 {captured:false, duplicate:true}.
     */
    Route::prefix('ai/leads')->name('api.v1.ai.leads.')->group(function () {
        Route::post('/capture', [AILeadController::class, 'capture'])
            ->middleware('throttle:ai-lead-capture')
            ->name('capture');
    });

    /**
     * AI Sales Agent — Upsell / Cross-Sell Routes (Phase 2 / Phase C)
     *
     * POST /api/v1/ai/upsell/suggestions - Returns top-N upsells + free-ship gap
     */
    Route::prefix('ai/upsell')->name('api.v1.ai.upsell.')->group(function () {
        Route::post('/suggestions', [AIUpsellController::class, 'suggestions'])
            ->middleware('throttle:ai-upsell')
            ->name('suggestions');
    });

    /**
     * AI Sales Agent — Knowledge management (Phase 2 / Phase D)
     *
     * POST /api/v1/ai/knowledge/faq - Merchant/internal FAQ upsert.
     *                                 Guarded by shopify.auth.
     */
    Route::prefix('ai/knowledge')->name('api.v1.ai.knowledge.')->middleware(['shopify.auth'])->group(function () {
        Route::post('/faq', [AIKnowledgeController::class, 'upsertFaq'])
            ->middleware('throttle:ai-knowledge')
            ->name('faq');
    });

    /**
     * AI Sales Agent — Conversion analytics (Phase 2 / Phase E)
     *
     * POST /api/v1/ai/analytics/event - Funnel event ingestion. Always 200.
     */
    Route::prefix('ai/analytics')->name('api.v1.ai.analytics.')->group(function () {
        Route::post('/event', [AIConversionEventController::class, 'store'])
            ->middleware('throttle:ai-analytics-event')
            ->name('event');
    });

    /**
     * AI Sales Agent — Shopify Customer Account OAuth bridge (Phase 3).
     *
     * GET /api/v1/ai/oauth/customer/start    - Redirect to Shopify auth (PKCE).
     * GET /api/v1/ai/oauth/customer/callback - Exchange code for token, persist.
     * GET /api/v1/ai/oauth/customer/status   - Check whether the chat session is
     *                                          authenticated against Customer
     *                                          Account API.
     */
    Route::prefix('ai/oauth/customer')->name('api.v1.ai.oauth.customer.')->group(function () {
        Route::get('/start', [AICustomerOAuthController::class, 'start'])
            ->middleware('throttle:ai-oauth-start')
            ->name('start');

        Route::get('/callback', [AICustomerOAuthController::class, 'callback'])
            ->name('callback');

        Route::get('/status', [AICustomerOAuthController::class, 'status'])
            ->name('status');

        Route::post('/logout', [AICustomerOAuthController::class, 'logout'])
            ->name('logout');
    });

    // ============================================
    // Protected Routes (Authentication Required)
    // ============================================

    Route::middleware(['shopify.auth'])->group(function () {

        /**
         * Profile Routes
         *
         * GET /api/v1/profile - Get customer profile and addresses
         * PUT /api/v1/profile - Update customer profile
         * POST /api/v1/profile/addresses - Add new address
         * PUT /api/v1/profile/addresses - Update address (address_id in body)
         * DELETE /api/v1/profile/addresses - Delete address (address_id in body)
         */
        Route::prefix('profile')->group(function () {
            Route::get('/', [ProfileController::class, 'index'])->name('api.v1.profile.index');
            Route::put('/', [ProfileController::class, 'update'])->name('api.v1.profile.update');
            Route::post('/addresses', [ProfileController::class, 'storeAddress'])->name('api.v1.profile.addresses.store');
            Route::put('/addresses', [ProfileController::class, 'updateAddress'])->name('api.v1.profile.addresses.update');
            Route::delete('/addresses', [ProfileController::class, 'destroyAddress'])->name('api.v1.profile.addresses.destroy');
        });

        /**
         * Wishlist Routes
         *
         * GET /api/v1/wishlist - Get customer wishlist
         * POST /api/v1/wishlist/items - Add product to wishlist
         * DELETE /api/v1/wishlist/items/{productId} - Remove product from wishlist
         *
         * Note: Product IDs are Shopify IDs and may contain special characters
         */
        Route::prefix('wishlist')->group(function () {
            Route::get('/', [WishlistController::class, 'index'])->name('api.v1.wishlist.index');
            Route::post('/items', [WishlistController::class, 'store'])->name('api.v1.wishlist.items.store');
            Route::delete('/items/{productId}', [WishlistController::class, 'destroy'])
                ->where('productId', '.*')
                ->name('api.v1.wishlist.items.destroy');
        });

        /**
         * Order Routes
         *
         * GET /api/v1/orders - List customer orders
         * GET /api/v1/orders/{orderId} - Get order details
         *
         * Note: Shopify IDs contain special characters and are URL-encoded automatically
         */
        Route::prefix('orders')->group(function () {
            Route::get('/', [OrderController::class, 'index'])->name('api.v1.orders.index');
            Route::get('/details', [OrderController::class, 'show'])
                // ->where('orderId', '.*')
                ->name('api.v1.orders.show');
        });

        /**
         * Push Notification Device Tokens
         *
         * POST   /api/v1/push/device-tokens - Register/refresh FCM token
         * DELETE /api/v1/push/device-tokens - Unregister token (logout)
         * PUT    /api/v1/push/preferences   - Opt in/out of marketing push
         * GET    /api/v1/push/notifications - List caller's notifications (in-app inbox)
         * GET    /api/v1/push/notifications/{pushNotification} - Notification detail (marks read)
         * DELETE /api/v1/push/notifications - Clear all (hides them; data kept)
         * DELETE /api/v1/push/notifications/{pushNotification} - Clear one (hides it; data kept)
         */
        Route::prefix('push')->group(function () {
            Route::post('/device-tokens', [DeviceTokenController::class, 'store'])
                ->name('api.v1.push.device-tokens.store');
            Route::delete('/device-tokens', [DeviceTokenController::class, 'destroy'])
                ->name('api.v1.push.device-tokens.destroy');
            Route::put('/preferences', [DeviceTokenController::class, 'updatePreferences'])
                ->name('api.v1.push.preferences.update');
            Route::get('/notifications', [NotificationController::class, 'index'])
                ->name('api.v1.push.notifications.index');
            Route::delete('/notifications', [NotificationController::class, 'clearAll'])
                ->name('api.v1.push.notifications.clear-all');
            Route::get('/notifications/{pushNotification}', [NotificationController::class, 'show'])
                ->name('api.v1.push.notifications.show');
            Route::delete('/notifications/{pushNotification}', [NotificationController::class, 'destroy'])
                ->name('api.v1.push.notifications.destroy');
        });
    });
});
