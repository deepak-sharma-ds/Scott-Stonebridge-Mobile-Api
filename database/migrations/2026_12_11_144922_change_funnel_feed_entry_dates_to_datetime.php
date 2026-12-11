<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A funnel's schedule dates are not limited to the range of a MySQL TIMESTAMP (it ends in 2038): the feed entry's
 * live_from and live_until become DATETIME. The values stay as they are (the application time zone wall clock).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funnel_feed_entries', function (Blueprint $table) {
            $table->dateTime('live_from')->nullable()->change();
            $table->dateTime('live_until')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('funnel_feed_entries', function (Blueprint $table) {
            $table->timestamp('live_from')->nullable()->change();
            $table->timestamp('live_until')->nullable()->change();
        });
    }
};
