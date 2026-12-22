<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    /** Month End Schedules > Store Progress > Add Missed Items. Only admin gets it; Accounting is given it in Roles. */
    public function up(): void
    {
        $permission = Permission::firstOrCreate(['name' => 'add missed month end count items', 'guard_name' => 'web']);
        Role::where('name', 'admin')->first()?->givePermissionTo($permission);

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Left in place: removing it could take away grants made in Roles since.
    }
};
