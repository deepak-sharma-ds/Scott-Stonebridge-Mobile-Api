<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tracks how many Needs Review reminders a held delivery has been included
     * in, and when the last one went out.
     */
    public function up(): void
    {
        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->unsignedSmallInteger('review_reminders_sent')->default(0)->after('needs_review_at');
            $table->timestamp('last_review_reminder_at')->nullable()->after('review_reminders_sent');
        });
    }

    public function down(): void
    {
        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->dropColumn(['review_reminders_sent', 'last_review_reminder_at']);
        });
    }
};
