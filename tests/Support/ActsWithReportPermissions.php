<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Support;

use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * Accounts that enter the panel and hold only the permissions a test names.
 */
trait ActsWithReportPermissions
{
    protected function userWith(string ...$permissionKeys): UserModel
    {
        $role = RoleModel::query()->create(['name' => 'tester_'.uniqid(), 'display_name' => 'Permissions tester']);

        foreach ($permissionKeys as $key) {
            $permission = PermissionModel::query()->firstOrCreate(
                ['key' => $key],
                ['label' => $key, 'resource' => 'activity-report', 'action' => 'test', 'module' => 'activity-report'],
            );
            $role->permissions()->attach($permission->id);
        }

        // The editor state gives `admin.access`, so the account enters the panel
        $user = UserModel::factory()->editor()->create();
        $user->roles()->attach($role->id);

        return $user;
    }
}
