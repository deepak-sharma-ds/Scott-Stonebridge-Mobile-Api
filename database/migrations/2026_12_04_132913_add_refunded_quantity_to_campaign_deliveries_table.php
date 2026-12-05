<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Units of the order line refunded so far, copied onto every delivery of
     * the line so held entries can show a "partly refunded" marker.
     */
    public function up(): void
    {
        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->unsignedSmallInteger('line_refunded_quantity')->default(0)->after('unit');
        });
    }

    public function down(): void
    {
        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->dropColumn('line_refunded_quantity');
        });
    }
};
