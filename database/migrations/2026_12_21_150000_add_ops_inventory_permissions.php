<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        app()['cache']->forget('spatie.permission.cache');

        $permissions = [
            'manage ops',
            'ops.items',
            'ops.cleaning-warehouse',
        ];

        foreach ($permissions as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        // Grant all new Ops permissions to Admin / Super Admin roles by default
        $adminRoles = Role::whereIn('name', ['Admin', 'Super Admin', 'admin', 'super-admin', 'super_admin'])->get();
        foreach ($adminRoles as $role) {
            foreach ($permissions as $name) {
                if (!$role->hasPermissionTo($name)) {
                    $role->givePermissionTo($name);
                }
            }
        }
    }

    public function down(): void
    {
        app()['cache']->forget('spatie.permission.cache');

        Permission::whereIn('name', [
            'manage ops',
            'ops.items',
            'ops.cleaning-warehouse',
        ])->delete();
    }
};
