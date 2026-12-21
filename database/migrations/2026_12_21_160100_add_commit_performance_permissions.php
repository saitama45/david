<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    /** Reports > Commit Performance. Only admin gets it; anyone else is given it in Roles. */
    public function up(): void
    {
        foreach (['view commit performance report', 'export commit performance report'] as $name) {
            $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
            Role::where('name', 'admin')->first()?->givePermissionTo($permission);
        }

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Left in place: removing them could take away grants made in Roles since.
    }
};
