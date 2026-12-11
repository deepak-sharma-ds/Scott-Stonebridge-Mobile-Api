<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The shared automatic discounts of the bundle Function (ADR 0032): at most one per Combine Class (0 to 3) and shop.
 * Every active funnel of that class has its rules on its variants, and this discount runs them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shared_bundle_discounts', function (Blueprint $table) {
            $table->id();
            $table->string('shop_domain');
            $table->unsignedTinyInteger('combine_class');
            $table->string('discount_id');
            $table->timestamps();

            $table->unique(['shop_domain', 'combine_class']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_bundle_discounts');
    }
};
