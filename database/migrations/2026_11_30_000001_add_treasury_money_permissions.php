<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Deposits into and transfers out of the main treasury used to be open to any
 * logged-in user. They now need these permissions (admins always pass).
 * Account Managers keep the ability; admins can grant it to others from the
 * permissions screen. Idempotent and does not touch any money data.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['deposit treasury', 'transfer treasury'];

    private const ROLES = ['admin', 'مدير حسابات'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        foreach (self::ROLES as $role) {
            Role::findOrCreate($role, 'web')->givePermissionTo(self::PERMISSIONS);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::whereIn('name', self::PERMISSIONS)->where('guard_name', 'web')->get()->each->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
