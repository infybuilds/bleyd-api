<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RbacSeeder extends Seeder
{
    /**
     * Seed baseline roles and permissions for API authorization.
     */
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $guard = 'sanctum';

        $permissions = [
            'tournament.create',
            'tournament.update.any',
            'tournament.delete.any',
            'tournament.player.manage',
            'tournament.bracket.manage',
            'incident.report.read',
            'incident.report.moderate',
            'ranking.manage',
            'organizer.approve',
        ];

        $permissionMap = [];
        foreach ($permissions as $permission) {
            $permissionMap[$permission] = Permission::findOrCreate($permission, $guard);
        }

        $roles = [
            'admin' => [
                'organizer.approve',
            ],
            'organizer' => [
                'tournament.create',
                'tournament.player.manage',
                'tournament.bracket.manage',
                'incident.report.read',
            ],
            'moderator' => [],
            'parent' => [],
            'player' => [],
        ];

        foreach ($roles as $roleName => $grantedPermissions) {
            $role = Role::findOrCreate($roleName, $guard);
            $role->syncPermissions(
                array_map(
                    static fn (string $permissionName) => $permissionMap[$permissionName],
                    $grantedPermissions
                )
            );
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
