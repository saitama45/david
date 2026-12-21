<?php

use App\Models\Setting;
use App\Models\Supplier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Auto-commit: an order CS has not committed by its commit cutoff is committed by the system
     * (AutoCommitService), and the Commit Performance report counts how often that happened.
     *
     * - suppliers: each ordering template's switch (the moment it was turned on) and cutoff.
     * - store_orders: the cutoff the order was measured against, fixed at its first commit, so
     *   changing a template's cutoff later never rewrites the results of past orders.
     * - store_order_items: when CS first committed the line (committed_date moves with every
     *   Confirm All) and when the system did.
     *
     * The business asked for every template that has a CS commit (2026-12-21), so those start on,
     * for the orders placed from now on.
     */
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            if (! Schema::hasColumn('suppliers', 'auto_commit_from')) {
                $table->dateTime('auto_commit_from')->nullable();
            }
            if (! Schema::hasColumn('suppliers', 'auto_commit_days_before')) {
                $table->unsignedTinyInteger('auto_commit_days_before')->default(1);
            }
            if (! Schema::hasColumn('suppliers', 'auto_commit_time')) {
                $table->string('auto_commit_time', 5)->default('23:59');
            }
            if (! Schema::hasColumn('suppliers', 'auto_commit_min_hours')) {
                $table->unsignedTinyInteger('auto_commit_min_hours')->default(4);
            }
        });

        Schema::table('store_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('store_orders', 'commit_deadline_at')) {
                $table->dateTime('commit_deadline_at')->nullable();
            }
            if (! Schema::hasColumn('store_orders', 'commit_short_notice')) {
                $table->boolean('commit_short_notice')->nullable();
            }
        });

        Schema::table('store_order_items', function (Blueprint $table) {
            if (! Schema::hasColumn('store_order_items', 'cs_committed_at')) {
                $table->dateTime('cs_committed_at')->nullable();
            }
            if (! Schema::hasColumn('store_order_items', 'auto_committed_at')) {
                $table->dateTime('auto_committed_at')->nullable();
            }
        });

        // Run once: a template someone switched off later must not come back on.
        if (Setting::get('commit_performance.tracked_from') === null) {
            $now = now()->format('Y-m-d H:i:s');

            DB::table('suppliers')
                ->whereNull('auto_commit_from')
                ->whereNotIn('supplier_code', [...Supplier::UNRESTRICTED_TEMPLATES, Supplier::COMMITTED_WHEN_PLACED])
                ->update(['auto_commit_from' => $now]);

            // Orders placed before this have no reliable record of when CS committed them.
            Setting::set('commit_performance.tracked_from', $now);
        }
    }

    public function down(): void
    {
        // Forward-only: the columns hold who committed each order, which nothing else records.
    }
};
