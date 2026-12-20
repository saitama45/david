<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many approval levels an entity's month end count passes before it is posted to stock:
 * 2 (Level 1 then Level 2, the rule until now), 1 (Level 1 is final) or 0 (the store's submit
 * posts it). Set on Month End Count Schedules > Configuration.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('month_end_count_settings', 'approval_levels')) {
            Schema::table('month_end_count_settings', function (Blueprint $table) {
                $table->unsignedTinyInteger('approval_levels')->default(2);
            });
        }
    }

    public function down(): void
    {
        // Forward-only: an entity's chosen levels would be lost.
    }
};
