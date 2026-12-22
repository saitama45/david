<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A line the office added to a store's count after it was posted (Add Missed Items): when,
     * by whom and why. Null on every line the store counted itself.
     */
    public function up(): void
    {
        Schema::table('month_end_count_items', function (Blueprint $table) {
            if (! Schema::hasColumn('month_end_count_items', 'added_after_posting_at')) {
                $table->dateTime('added_after_posting_at')->nullable();
            }
            if (! Schema::hasColumn('month_end_count_items', 'added_after_posting_by')) {
                $table->unsignedBigInteger('added_after_posting_by')->nullable();
            }
            if (! Schema::hasColumn('month_end_count_items', 'added_after_posting_reason')) {
                $table->string('added_after_posting_reason', 1000)->nullable();
            }
        });
    }

    public function down(): void
    {
        // Left in place: dropping them would lose who added which line and why.
    }
};
