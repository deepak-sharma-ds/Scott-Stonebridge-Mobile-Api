<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The indexed triggers of the Storefront Feed (ADR 0033): which products, collections and tags make a funnel's
 * entry apply to a page. Product and collection ids are stored as given; a tag is stored as the hash of its
 * lower-cased text, so every value is short and the index is safe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('funnel_feed_triggers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('funnel_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('value', 64);

            $table->index(['kind', 'value']);
            $table->unique(['funnel_id', 'kind', 'value']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('funnel_feed_triggers');
    }
};
