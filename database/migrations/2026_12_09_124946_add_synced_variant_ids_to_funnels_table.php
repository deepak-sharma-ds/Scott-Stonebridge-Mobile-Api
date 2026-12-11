<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The variants whose Variant Rule list held this funnel at its last sync (shared bundle discount, ADR 0032), so a
 * sync can also clean up variants the funnel has since left. Empty until the rule sync writes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funnels', function (Blueprint $table) {
            $table->json('synced_variant_ids')->nullable()->after('discount_ids');
        });
    }

    public function down(): void
    {
        Schema::table('funnels', function (Blueprint $table) {
            $table->dropColumn('synced_variant_ids');
        });
    }
};
