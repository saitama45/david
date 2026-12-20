<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks a wastage line posted the moment the store saved it, while its entity's Wastage Settings
 * required no approval. Such a line is final (approved_lvl2) with no approver, which is otherwise
 * indistinguishable from an old record that lost its approver.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('wastages', 'posted_without_approval')) {
            Schema::table('wastages', function (Blueprint $table) {
                $table->boolean('posted_without_approval')->default(false);
            });
        }
    }

    public function down(): void
    {
        // Forward-only: the mark on records already posted would be lost.
    }
};
