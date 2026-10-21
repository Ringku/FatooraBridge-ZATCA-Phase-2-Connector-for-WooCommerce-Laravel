<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Syncs permissions and global role templates from config/access.php. Idempotent.
 */
class AccessControlSeeder extends Seeder
{
    public function run(): void
    {
        $guard = config('access.guard');
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();
        $registrar->setPermissionsTeamId(null);

        foreach (array_unique(config('access.permissions')) as $name) {
            Permission::findOrCreate($name, $guard);
        }
        $registrar->forgetCachedPermissions();

        foreach (config('access.roles') as $name => $permissions) {
            $role = Role::query()->whereNull('organization_id')->where('name', $name)->where('guard_name', $guard)->first()
                ?? Role::create(['name' => $name, 'guard_name' => $guard, 'organization_id' => null]);

            $role->syncPermissions(array_values(array_unique($permissions)));
        }

        $registrar->forgetCachedPermissions();
    }
}
