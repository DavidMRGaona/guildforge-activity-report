<?php

declare(strict_types=1);

namespace Modules\ActivityReport;

use App\Application\Modules\DTOs\PermissionDTO;
use App\Modules\ModuleServiceProvider;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories\EloquentActivityReportRepository;
use Modules\ActivityReport\Infrastructure\Services\ActivityReportService;
use Modules\ActivityReport\Policies\ActivityReportPolicy;

/**
 * Activity report («Memoria de actividades»): the yearly report of what the association did,
 * for its assembly and for public bodies. A panel tool for the board; resources are discovered
 * from src/Filament/Resources.
 */
final class ActivityReportServiceProvider extends ModuleServiceProvider
{
    public function moduleName(): string
    {
        return 'activity-report';
    }

    public function register(): void
    {
        parent::register();

        $this->app->bind(ActivityReportRepositoryInterface::class, EloquentActivityReportRepository::class);
        $this->app->bind(ActivityReportServiceInterface::class, ActivityReportService::class);
    }

    /**
     * @return array<class-string, class-string>
     */
    public function registerPolicies(): array
    {
        return [ActivityReportModel::class => ActivityReportPolicy::class];
    }

    /**
     * Stored as "activity-report:activity-report.manage", suggested for no role: an administrator
     * gives it to the roles of the board in the role editor.
     *
     * @return array<PermissionDTO>
     */
    public function registerPermissions(): array
    {
        return [
            new PermissionDTO(
                name: 'activity-report.manage',
                label: __('activity-report::messages.permissions.manage'),
                group: __('activity-report::messages.title'),
                description: __('activity-report::messages.permissions.manage_description'),
                module: $this->moduleName(),
            ),
        ];
    }
}
