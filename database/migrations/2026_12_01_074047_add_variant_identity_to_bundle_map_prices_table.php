<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MAP prices are keyed by the Shopify variant ID first and by SKU second (ADR 0029).
 * Existing rows stay SKU-only until `bundles:backfill-map-variants` stamps their variant.
 * "One row per SKU" is enforced by the application for rows without a variant ID, so the
 * database-level unique on `sku` becomes a plain index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bundle_map_prices', function (Blueprint $table) {
            $table->dropUnique(['sku']);
        });

        Schema::table('bundle_map_prices', function (Blueprint $table) {
            $table->string('sku')->nullable()->change();
        });

        Schema::table('bundle_map_prices', function (Blueprint $table) {
            $table->string('variant_id')->nullable()->unique()->after('id');
            $table->string('product_id')->nullable()->index()->after('variant_id');
            $table->string('label')->nullable()->after('sku');
            $table->index('sku');
        });
    }

    public function down(): void
    {
        Schema::table('bundle_map_prices', function (Blueprint $table) {
            $table->dropIndex(['sku']);
            $table->dropUnique(['variant_id']);
            $table->dropIndex(['product_id']);
            $table->dropColumn(['variant_id', 'product_id', 'label']);
        });

        Schema::table('bundle_map_prices', function (Blueprint $table) {
            $table->string('sku')->nullable(false)->change();
            $table->unique('sku');
        });
    }
};
