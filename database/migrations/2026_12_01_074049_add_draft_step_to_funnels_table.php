<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Furthest wizard step (1 Trigger, 2 Offer, 3 Summary) a draft funnel reached, so it reopens in the
 * right place (ADR 0030). Null for funnels that were never saved as a draft.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funnels', function (Blueprint $table) {
            $table->unsignedTinyInteger('draft_step')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('funnels', function (Blueprint $table) {
            $table->dropColumn('draft_step');
        });
    }
};
