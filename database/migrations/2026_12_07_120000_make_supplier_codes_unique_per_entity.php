<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An ordering template's code (and name) is unique per entity, so TC can have its own CPO
 * beside Nono's. 2026_06_15_000016 left suppliers.supplier_code globally unique because
 * user_suppliers pointed at it by code alone; the assignment now carries the entity too,
 * and its foreign key names both columns. Nothing is deleted: only keys and indexes move.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->dropForeignKeyIfExists('user_suppliers', 'user_suppliers_supplier_code_foreign');

        if (! Schema::hasColumn('user_suppliers', 'entity_id')) {
            Schema::table('user_suppliers', function (Blueprint $t) {
                $t->unsignedBigInteger('entity_id')->nullable()->after('user_id');
            });
        }

        // Codes are still unique at this point, so each assignment has exactly one supplier.
        DB::statement('
            UPDATE us SET us.entity_id = s.entity_id
            FROM user_suppliers us
            JOIN suppliers s ON s.supplier_code = us.supplier_code
            WHERE us.entity_id IS NULL
        ');

        // The old primary key (user_id, supplier_code) would refuse CPO in a second entity.
        $this->dropPrimaryKeyIfExists('user_suppliers');
        Schema::table('user_suppliers', function (Blueprint $t) {
            $t->unique(['user_id', 'entity_id', 'supplier_code']);
        });

        $this->dropIndexIfExists('suppliers', 'suppliers_supplier_code_unique');
        Schema::table('suppliers', function (Blueprint $t) {
            $t->unique(['entity_id', 'supplier_code']);
        });

        // Same tables and actions as the key it replaces: deleting a supplier drops its assignments.
        Schema::table('user_suppliers', function (Blueprint $t) {
            $t->foreign(['entity_id', 'supplier_code'])
                ->references(['entity_id', 'supplier_code'])
                ->on('suppliers')
                ->cascadeOnDelete();
        });
    }

    /** Only for a disposable database: it fails once two entities share a code. */
    public function down(): void
    {
        Schema::table('user_suppliers', function (Blueprint $t) {
            $t->dropForeign(['entity_id', 'supplier_code']);
            $t->dropUnique(['user_id', 'entity_id', 'supplier_code']);
        });
        Schema::table('suppliers', function (Blueprint $t) {
            $t->dropUnique(['entity_id', 'supplier_code']);
            $t->unique('supplier_code');
        });
        Schema::table('user_suppliers', function (Blueprint $t) {
            $t->dropColumn('entity_id');
            $t->primary(['user_id', 'supplier_code'], 'user_suppliers_user_id_supplier_code_primary');
            $t->foreign('supplier_code')->references('supplier_code')->on('suppliers')->onDelete('cascade');
        });
    }

    private function dropForeignKeyIfExists(string $table, string $name): void
    {
        $exists = DB::selectOne(
            'SELECT 1 AS found FROM sys.foreign_keys WHERE name = ? AND parent_object_id = OBJECT_ID(?)',
            [$name, $table]
        );

        if ($exists) {
            Schema::table($table, fn (Blueprint $t) => $t->dropForeign($name));
        }
    }

    private function dropPrimaryKeyIfExists(string $table): void
    {
        $name = DB::selectOne(
            "SELECT name FROM sys.key_constraints WHERE type = 'PK' AND parent_object_id = OBJECT_ID(?)",
            [$table]
        )?->name;

        if ($name) {
            Schema::table($table, fn (Blueprint $t) => $t->dropPrimary($name));
        }
    }

    private function dropIndexIfExists(string $table, string $name): void
    {
        $exists = DB::selectOne(
            'SELECT 1 AS found FROM sys.indexes WHERE name = ? AND object_id = OBJECT_ID(?)',
            [$name, $table]
        );

        if ($exists) {
            Schema::table($table, fn (Blueprint $t) => $t->dropUnique($name));
        }
    }
};
