<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Default Offer Item of an Offer Product: the variant preselected in the storefront dropdown
 * (ADR 0031). At most one per product in a funnel; when none is flagged the first one is the default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funnel_items', function (Blueprint $table) {
            $table->boolean('is_default')->default(false)->after('position');
        });
    }

    public function down(): void
    {
        Schema::table('funnel_items', function (Blueprint $table) {
            $table->dropColumn('is_default');
        });
    }
};
