<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who released a held delivery and who cancelled one, for single and bulk
     * admin actions alike.
     */
    public function up(): void
    {
        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->foreignId('released_by')->nullable()->after('needs_review_at')->constrained('users')->nullOnDelete();
            $table->timestamp('released_at')->nullable()->after('released_by');
            $table->foreignId('cancelled_by')->nullable()->after('released_at')->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable()->after('cancelled_by');
        });
    }

    public function down(): void
    {
        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('released_by');
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['released_at', 'cancelled_at']);
        });
    }
};
