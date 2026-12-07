<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Changing a supplier's code in Suppliers > Edit failed with a 500 once users were assigned to
 * it: the assignment's key refused the new code. It now follows the code (and still goes with
 * the supplier when the supplier is deleted).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_suppliers', function (Blueprint $t) {
            $t->dropForeign(['entity_id', 'supplier_code']);
        });

        Schema::table('user_suppliers', function (Blueprint $t) {
            $t->foreign(['entity_id', 'supplier_code'])
                ->references(['entity_id', 'supplier_code'])
                ->on('suppliers')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('user_suppliers', function (Blueprint $t) {
            $t->dropForeign(['entity_id', 'supplier_code']);
        });

        Schema::table('user_suppliers', function (Blueprint $t) {
            $t->foreign(['entity_id', 'supplier_code'])
                ->references(['entity_id', 'supplier_code'])
                ->on('suppliers')
                ->cascadeOnDelete();
        });
    }
};
