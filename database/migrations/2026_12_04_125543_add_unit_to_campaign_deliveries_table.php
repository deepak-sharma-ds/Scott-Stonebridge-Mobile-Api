<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One delivery per unit of a line item (ADR 0032): the key becomes line
     * item + unit number. Existing rows are unit 1. The customer email may be
     * empty so a purchase with no email can be held for an admin to fix.
     */
    public function up(): void
    {
        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->unsignedSmallInteger('unit')->default(1)->after('shopify_line_item_id');
            $table->dropUnique('campaign_deliveries_shopify_line_item_id_unique');
            $table->unique(['shopify_line_item_id', 'unit'], 'campaign_deliveries_line_item_unit_unique');
            $table->string('customer_email')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->dropUnique('campaign_deliveries_line_item_unit_unique');
            $table->unique('shopify_line_item_id');
            $table->dropColumn('unit');
            $table->string('customer_email')->nullable(false)->change();
        });
    }
};
