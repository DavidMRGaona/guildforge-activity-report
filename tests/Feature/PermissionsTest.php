<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature;

use App\Application\Authorization\Services\PermissionRegistryInterface;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Tests\Support\Modules\ModuleTestCase;

final class PermissionsTest extends ModuleTestCase
{
    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    public function test_enabling_the_module_registers_its_only_permission(): void
    {
        $permissions = $this->app->make(PermissionRegistryInterface::class)->forModule('activity-report');

        $this->assertCount(1, $permissions);
        $permission = array_first($permissions);
        // Written out as the core stores it: it is what the role editor grants
        $this->assertSame('activity-report:activity-report.manage', $permission->key);
        $this->assertSame(ActivityReportPermissions::MANAGE, $permission->key);
        $this->assertSame('Gestionar las memorias de actividades', $permission->label);
        $this->assertSame('Memoria de actividades', $permission->group);
        $this->assertNotSame('', (string) $permission->description);
    }

    /**
     * An administrator ticks it for the roles of the board the association creates
     */
    public function test_it_is_suggested_for_no_role_and_is_not_admin_only(): void
    {
        foreach ($this->app->make(PermissionRegistryInterface::class)->forModule('activity-report') as $permission) {
            $this->assertSame([], $permission->defaultRoles);
            $this->assertFalse($permission->adminOnly);
        }
    }
}
