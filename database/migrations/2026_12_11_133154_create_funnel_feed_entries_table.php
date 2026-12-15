<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Storefront Feed (ADR 0033): one row per published funnel, holding the funnel as the widget reads it. A row
 * exists only after the funnel's sync succeeded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('funnel_feed_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('funnel_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('shop_domain')->index();
            $table->json('payload');
            $table->timestamp('live_from')->nullable();
            $table->timestamp('live_until')->nullable();
            $table->boolean('trigger_all')->default(false);
            $table->boolean('has_cart_value')->default(false);
            $table->boolean('product_page')->default(false);
            $table->boolean('cart_page')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('funnel_feed_entries');
    }
};
