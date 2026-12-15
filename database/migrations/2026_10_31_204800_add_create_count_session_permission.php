<?php

use App\Models\Permission;
use App\Models\PermissionGroup;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $permission = Permission::firstOrCreate(
            [
                'name' => 'create count session',
                'guard_name' => 'web',
            ]
        );

        $inventoryGroup = PermissionGroup::where('name', 'inventory')->first();
        if ($inventoryGroup && $permission->permission_group_id !== $inventoryGroup->id) {
            $permission->permission_group_id = $inventoryGroup->id;
            $permission->save();
        }

        $roleNames = Role::query()
            ->whereHas('permissions', function ($query) {
                $query->where('name', 'manage inventory counts');
            })
            ->orWhereIn('name', ['admin', 'super-admin', 'manager'])
            ->pluck('name')
            ->unique()
            ->all();

        foreach ($roleNames as $roleName) {
            $role = Role::findByName($roleName, 'web');
            if (!$role->hasPermissionTo('create count session')) {
                $role->givePermissionTo('create count session');
            }
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permission = Permission::where('name', 'create count session')
            ->where('guard_name', 'web')
            ->first();

        if ($permission) {
            $permission->delete();
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
