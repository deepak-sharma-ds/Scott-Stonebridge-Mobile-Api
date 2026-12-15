<?php

use App\Http\Controllers\Admin\AnalyticsController;
use App\Http\Controllers\Admin\AudioController;
use App\Http\Controllers\Admin\AudioStreamController;
use App\Http\Controllers\Admin\AvailabilityCalendarController;
use App\Http\Controllers\Admin\AvailabilityGenerationController;
use App\Http\Controllers\Admin\AvailabilitySlotController;
use App\Http\Controllers\Admin\AvailabilityTemplateController;
use App\Http\Controllers\Admin\BookingController;
use App\Http\Controllers\Admin\CampaignDeliveryController;
use App\Http\Controllers\Admin\CampaignProductController;
use App\Http\Controllers\Admin\ConfigurationsController;
use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\CustomerEntitlementController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\EmailReadingController;
use App\Http\Controllers\Admin\EmailReadingProductController;
use App\Http\Controllers\Admin\MarketingCampaignController;
use App\Http\Controllers\Admin\PackageController;
use App\Http\Controllers\Admin\ReadingImageController;
use App\Http\Controllers\Admin\ReportingController;
use App\Http\Controllers\Admin\RichTextUploadController;
use App\Http\Controllers\Admin\UnlistedProductController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\WebhookEventController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RoleController;
use Illuminate\Support\Facades\Route;

Route::post('/configurations/make-slug', [ConfigurationsController::class, 'make_slug'])->name('configurations.make_slug');
Route::post('/configurations/upload-files', [ConfigurationsController::class, 'upload_files'])->name('configurations.upload_files');
Route::post('/configurations/remove-file', [ConfigurationsController::class, 'remove_file'])->name('configurations.remove_files');

Route::middleware(['auth'])->prefix('admin')->group(function () {

    /* Route for configurations */
    Route::match(['get'], '/configurations', [ConfigurationsController::class, 'admin_prefix'])->name('admin.configurations');
    Route::match(['get'], '/configurations/index', [ConfigurationsController::class, 'admin_index'])->name('admin.configurations.admin_index');
    Route::match(['get', 'post'], '/configurations/add', [ConfigurationsController::class, 'admin_add'])->name('admin.configurations.admin_add');
    Route::match(['get', 'post'], '/configurations/edit/{id}', [ConfigurationsController::class, 'admin_edit'])->name('admin.configurations.admin_edit');
    Route::match(['get'], '/configurations/delete/{id}', [ConfigurationsController::class, 'admin_delete'])->name('admin.configurations.admin_delete');
    Route::match(['get'], '/configurations/view/{id?}', [ConfigurationsController::class, 'admin_view'])->name('admin.configurations.admin_view');
    Route::match(['get', 'post'], '/configurations/prefix/{prefix?}', [ConfigurationsController::class, 'admin_prefix'])->name('admin.configurations.admin_prefix');
    Route::match(['post'], '/configurations/save_config/{prefix}', [ConfigurationsController::class, 'save_config'])->name('admin.configurations.save_config');
    Route::match(['get'], '/configurations/change/{id}', [ConfigurationsController::class, 'admin_change'])->name('admin.configurations.admin_change');
    Route::match(['get'], '/configurations/moveup/{id}', [ConfigurationsController::class, 'admin_moveup'])->name('admin.configurations.admin_moveup');
    Route::match(['get'], '/configurations/movedown/{id}', [ConfigurationsController::class, 'admin_movedown'])->name('admin.configurations.admin_movedown');

    /* User Logs */

    Route::resource('roles', RoleController::class);
    Route::resource('users', UserController::class);

    /* Store */
    Route::name('admin.')->group(function () {
        // Time Availability
        // Route::resource('availability', AvailabilitySlotController::class);
        // Route::post('availability/delete-date/{id}', [AvailabilitySlotController::class, 'deleteDate'])->name('availability.delete-date');
        // Route::delete('/availability/time-slot/{id}', [AvailabilitySlotController::class, 'deleteTimeSlot']);

        // Availability Templates (New Flow)
        Route::get('availability-templates', [AvailabilityTemplateController::class, 'index'])->name('availability_templates.index');
        Route::get('availability-templates/create', [AvailabilityTemplateController::class, 'create'])->name('availability_templates.create');
        Route::post('availability-templates', [AvailabilityTemplateController::class, 'store'])->name('availability_templates.store');
        Route::delete('availability-templates/{id}', [AvailabilityTemplateController::class, 'destroy'])->name('availability_templates.destroy');

        // Generate Availability
        Route::get('availability/generate', [AvailabilityGenerationController::class, 'showForm'])->name('availability_templates.generate.form');
        Route::post('availability/generate', [AvailabilityGenerationController::class, 'generate'])->name('availability_templates.generate');

        // Calendar UI
        Route::get('availability/calendar', [AvailabilityCalendarController::class, 'index'])->name('availability.calendar');
        Route::get('availability/calendar/events', [AvailabilityCalendarController::class, 'events'])->name('availability.calendar.events');

        // CRUD for date
        Route::get('availability/calendar/day/{date}', [AvailabilityCalendarController::class, 'day'])->where('date', '\d{4}-\d{2}-\d{2}')->name('availability.calendar.day'); // date: YYYY-mm-dd
        Route::post('availability/calendar/day/{date}', [AvailabilityCalendarController::class, 'storeDay'])->where('date', '\d{4}-\d{2}-\d{2}')->name('availability.calendar.day.store');
        Route::delete('availability/calendar/day/{date}', [AvailabilityCalendarController::class, 'deleteDay'])->where('date', '\d{4}-\d{2}-\d{2}')->name('availability.calendar.day.delete');

        // Delete slot
        Route::delete('availability/calendar/slot/{id}', [AvailabilityCalendarController::class, 'deleteSlot'])->where('id', '[0-9]+')->name('availability.calendar.slot.delete');

        // Manage Customers/Users
        Route::prefix('customers')->group(function () {
            Route::get('/', [CustomerController::class, 'index'])->name('customers.index');
            Route::get('/details/{id}', [CustomerController::class, 'show'])->name('customers.show');

            Route::post('/{id}/suspend', [CustomerController::class, 'suspend'])->name('customers.suspend');
            Route::post('/{id}/unsuspend', [CustomerController::class, 'unsuspend'])->name('customers.unsuspend');

            Route::delete('/{id}', [CustomerController::class, 'destroy'])->name('customers.destroy');

            Route::get('/export-data', [CustomerController::class, 'exportCsv'])->name('customers.export');
        });

        // Analytics
        Route::name('analytics.')->prefix('analytics')->group(function () {
            Route::get('/dashboard', [AnalyticsController::class, 'dashboard'])->name('dashboard');
            Route::get('/top-products', [AnalyticsController::class, 'topProducts'])->name('top.products');
            Route::get('/activity', [AnalyticsController::class, 'activityTrends'])->name('activity');

            Route::get('/sales-timeseries', [AnalyticsController::class, 'salesTimeseries'])->name('sales.timeseries');
        });

        // Reporting
        Route::name('reporting.')->prefix('reporting')->group(function () {
            Route::get('/export/searches', [ReportingController::class, 'exportSearches'])->name('export.searches');
            Route::get('/export/downloads', [ReportingController::class, 'exportDownloads'])->name('export.downloads');
            Route::get('/sales', [ReportingController::class, 'salesReport'])->name('sales.report');

            Route::get('/sales/export', [ReportingController::class, 'exportSales'])->name('sales.export'); // implement
            Route::get('/activities/export', [ReportingController::class, 'exportActivities'])->name('activities.export');
        });

        // Email Reading management (deliveries)
        Route::prefix('email-readings')->name('email_readings.')->group(function () {
            Route::get('/', [EmailReadingController::class, 'index'])->name('index');
            Route::get('/export', [EmailReadingController::class, 'export'])->name('export');
            Route::get('/create', [EmailReadingController::class, 'create'])->name('create');
            Route::post('/', [EmailReadingController::class, 'store'])->name('store');
            Route::get('/{delivery}', [EmailReadingController::class, 'show'])->name('show');
            Route::get('/{delivery}/edit', [EmailReadingController::class, 'edit'])->name('edit');
            Route::match(['GET', 'POST'], '/{delivery}/preview', [EmailReadingController::class, 'preview'])->name('preview');
            Route::put('/{delivery}', [EmailReadingController::class, 'update'])->name('update');
            Route::post('/{delivery}/regenerate', [EmailReadingController::class, 'regenerate'])->name('regenerate');
            Route::put('/{delivery}/digest', [EmailReadingController::class, 'updateDigest'])->name('update_digest');
            Route::post('/{delivery}/digest/regenerate', [EmailReadingController::class, 'regenerateDigest'])->name('regenerate_digest');
            Route::post('/{delivery}/send', [EmailReadingController::class, 'sendNow'])->name('send');
            Route::post('/{delivery}/cancel', [EmailReadingController::class, 'cancel'])->name('cancel');
            Route::post('/{delivery}/reactivate', [EmailReadingController::class, 'reactivate'])->name('reactivate');
            Route::post('/{delivery}/approve-compliance', [EmailReadingController::class, 'approveCompliance'])->name('approve_compliance');
            Route::post('/{delivery}/mark-sent', [EmailReadingController::class, 'markSent'])->name('mark_sent');
            Route::post('/{delivery}/retry-fulfillment', [EmailReadingController::class, 'retryFulfillment'])->name('retry_fulfillment');
            Route::delete('/{delivery}', [EmailReadingController::class, 'destroy'])->name('destroy');
        });

        // Customer-uploaded reading images (private, admin-only viewer)
        Route::get('reading-uploads/{token}', [ReadingImageController::class, 'show'])
            ->where('token', '[A-Za-z0-9]{40}')
            ->name('reading_uploads.show');

        // Rich-text editor image uploads (shared by campaign + reading product email templates)
        Route::post('rich-text-uploads', [RichTextUploadController::class, 'store'])->name('rich-text-uploads.store');

        // Reading Products (email reading templates)
        Route::post('email-reading-products/test', [EmailReadingProductController::class, 'test'])->name('email-reading-products.test');
        Route::match(['GET', 'POST'], 'email-reading-products/{emailReadingProduct}/preview', [EmailReadingProductController::class, 'preview'])->name('email-reading-products.preview');
        Route::post('email-reading-products/{emailReadingProduct}/send-test', [EmailReadingProductController::class, 'sendTest'])->name('email-reading-products.send-test');
        Route::post('email-reading-products/{emailReadingProduct}/toggle', [EmailReadingProductController::class, 'toggleActive'])->name('email-reading-products.toggle');
        // Reading Catalog Sync picker (collections -> products, no local mirror table — ADR 0018)
        Route::get('email-reading-products/sync', [EmailReadingProductController::class, 'syncForm'])->name('email-reading-products.sync.form');
        Route::get('email-reading-products/sync/collections', [EmailReadingProductController::class, 'syncCollections'])->name('email-reading-products.sync.collections');
        Route::get('email-reading-products/sync/products', [EmailReadingProductController::class, 'syncProducts'])->name('email-reading-products.sync.products');
        Route::post('email-reading-products/sync', [EmailReadingProductController::class, 'syncStore'])->name('email-reading-products.sync.store');
        Route::resource('email-reading-products', EmailReadingProductController::class)->except(['show']);

        // Unlisted Products (local catalog synced from Shopify — feeds the campaign product picker)
        Route::post('unlisted-products/sync', [UnlistedProductController::class, 'sync'])->name('unlisted-products.sync');
        Route::resource('unlisted-products', UnlistedProductController::class)->only(['index', 'edit', 'update']);

        // VIP Campaigns (Campaign Email Automation admin registry)
        Route::get('marketing-campaigns/{marketingCampaign}/products/available', [CampaignProductController::class, 'available'])->name('marketing-campaigns.products.available');
        Route::post('marketing-campaigns/{marketingCampaign}/products', [CampaignProductController::class, 'store'])->name('marketing-campaigns.products.store');
        Route::delete('marketing-campaigns/{marketingCampaign}/products/{campaignProduct}', [CampaignProductController::class, 'destroy'])->name('marketing-campaigns.products.destroy');
        Route::match(['GET', 'POST'], 'marketing-campaigns/{marketingCampaign}/products/{campaignProduct}/preview', [CampaignProductController::class, 'preview'])->name('marketing-campaigns.products.preview');
        Route::post('marketing-campaigns/{marketingCampaign}/products/{campaignProduct}/send-test', [CampaignProductController::class, 'sendTest'])->name('marketing-campaigns.products.send-test');
        Route::post('marketing-campaigns/{marketingCampaign}/products/{campaignProduct}/generate', [CampaignProductController::class, 'generate'])->name('marketing-campaigns.products.generate');
        Route::post('marketing-campaigns/{marketingCampaign}/products/{campaignProduct}/validate-body', [CampaignProductController::class, 'validateBody'])->name('marketing-campaigns.products.validate-body');
        Route::post('marketing-campaigns/{marketingCampaign}/products/{campaignProduct}/respond', [CampaignProductController::class, 'respond'])->name('marketing-campaigns.products.respond');
        Route::resource('marketing-campaigns', MarketingCampaignController::class);

        // Campaign Deliveries (Campaign Email Automation admin listing)
        Route::prefix('campaign-deliveries')->name('campaign_deliveries.')->group(function () {
            Route::get('/', [CampaignDeliveryController::class, 'index'])->name('index');
            Route::get('/export', [CampaignDeliveryController::class, 'export'])->name('export');
            Route::post('/bulk/release', [CampaignDeliveryController::class, 'bulkRelease'])->name('bulk_release');
            Route::post('/bulk/cancel', [CampaignDeliveryController::class, 'bulkCancel'])->name('bulk_cancel');
            Route::get('/{delivery}', [CampaignDeliveryController::class, 'show'])->name('show');
            Route::get('/{delivery}/edit', [CampaignDeliveryController::class, 'edit'])->name('edit');
            Route::match(['GET', 'POST'], '/{delivery}/preview', [CampaignDeliveryController::class, 'preview'])->name('preview');
            Route::put('/{delivery}', [CampaignDeliveryController::class, 'update'])->name('update');
            Route::post('/{delivery}/send', [CampaignDeliveryController::class, 'send'])->name('send');
            Route::post('/{delivery}/release', [CampaignDeliveryController::class, 'release'])->name('release');
            Route::post('/{delivery}/cancel', [CampaignDeliveryController::class, 'cancel'])->name('cancel');
            Route::post('/{delivery}/reactivate', [CampaignDeliveryController::class, 'reactivate'])->name('reactivate');
            Route::post('/{delivery}/mark-sent', [CampaignDeliveryController::class, 'markSent'])->name('mark_sent');
            Route::post('/{delivery}/retry-fulfillment', [CampaignDeliveryController::class, 'retryFulfillment'])->name('retry_fulfillment');
            Route::delete('/{delivery}', [CampaignDeliveryController::class, 'destroy'])->name('destroy');
        });

        // Webhook inbox (stored Shopify events + replay)
        Route::prefix('webhook-events')->name('webhook_events.')->group(function () {
            Route::get('/', [WebhookEventController::class, 'index'])->name('index');
            Route::post('/{event}/replay', [WebhookEventController::class, 'replay'])->name('replay');
        });
    });

    // Scheduled Meetings
    Route::get('booking-inquiries', [BookingController::class, 'index'])->name('admin.scheduled-meetings');
    Route::get('booking/{id}/view', [BookingController::class, 'view'])->name('admin.booking.view');
    Route::post('booking/store', [BookingController::class, 'store'])->name('admin.booking.store');
    Route::put('booking/reschedule', [BookingController::class, 'reschedule'])->name('admin.booking.reschedule');
    Route::get('google-calendar/auth', [BookingController::class, 'adminGoogleAuth'])->name('admin.google.auth');
    Route::get('google-calendar/status', [BookingController::class, 'googleCalendarStatus'])->name('admin.google.status');
    Route::post('google-calendar/setup', [BookingController::class, 'setupSubCalendar'])->name('admin.google.setup');
    Route::put('booking/cancel', [BookingController::class, 'cancel'])->name('admin.booking.cancel');
    Route::get('get-time-slots', [BookingController::class, 'getTimeSlots'])->name('admin.get.time-slots');

    // Audio & Packages
    Route::resource('packages', PackageController::class);
    Route::resource('audios', AudioController::class);

    // Route::get('/stream/audio/{id}', [AudioStreamController::class, 'stream'])
    // 	->name('audio.stream');
    // ->middleware('auth'); // or your custom auth for Shopify tag

    // Manage Subscribed Customers of audio purchases
    Route::get('customer-entitlements', [CustomerEntitlementController::class, 'index'])
        ->name('admin.customer.entitlements.index');
    Route::get('customer-entitlements/{customerEntitlement}/edit', [CustomerEntitlementController::class, 'edit'])
        ->name('admin.customer.entitlements.edit');
    Route::put('customer-entitlements/{customerEntitlement}', [CustomerEntitlementController::class, 'update'])
        ->name('admin.customer.entitlements.update');
});

Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->middleware(['auth', 'verified'])->name('dashboard');

    Route::middleware('auth')->group(function () {
        Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
        Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
        Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    });
});

Route::get('/admin/media/hls/{audio}/{file?}', [AudioStreamController::class, 'stream'])
    ->where('file', '.*')
    ->name('audio.stream');
