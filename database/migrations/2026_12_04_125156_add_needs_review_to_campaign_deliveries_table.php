<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Needs Review is a status value; these columns carry why and since when.
     * `needs_review_at` feeds the "held for N days" display and the reminders.
     */
    public function up(): void
    {
        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->string('review_reason', 64)->nullable()->after('error_message');
            $table->text('review_message')->nullable()->after('review_reason');
            $table->timestamp('needs_review_at')->nullable()->after('review_message');
        });
    }

    public function down(): void
    {
        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->dropColumn(['review_reason', 'review_message', 'needs_review_at']);
        });
    }
};
