<?php

declare(strict_types=1);

namespace Modules\ActivityReport;

use App\Application\Modules\DTOs\PermissionDTO;
use App\Modules\ModuleServiceProvider;
use Filament\Pages\Page;
use Illuminate\Console\Scheduling\Schedule;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Application\Services\ActivityReviewServiceInterface;
use Modules\ActivityReport\Application\Services\DraftGeneratorInterface;
use Modules\ActivityReport\Application\Services\EditionContentsServiceInterface;
use Modules\ActivityReport\Application\Services\ReportClosingServiceInterface;
use Modules\ActivityReport\Application\Services\ReportGenerationServiceInterface;
use Modules\ActivityReport\Application\Services\ReportSettingsServiceInterface;
use Modules\ActivityReport\Application\Services\ReportTextsServiceInterface;
use Modules\ActivityReport\Console\ReleaseAbandonedGenerationsCommand;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\DraftRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\ReviewRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\TextsRepositoryInterface;
use Modules\ActivityReport\Filament\Pages\ActivityReportSettingsPage;
use Modules\ActivityReport\Infrastructure\Generation\DraftGenerator;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories\EloquentActivityReportRepository;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories\EloquentDraftRepository;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories\EloquentTextsRepository;
use Modules\ActivityReport\Infrastructure\Services\ActivityReportService;
use Modules\ActivityReport\Infrastructure\Services\ActivityReviewService;
use Modules\ActivityReport\Infrastructure\Services\EditionContentsService;
use Modules\ActivityReport\Infrastructure\Services\ReportClosingService;
use Modules\ActivityReport\Infrastructure\Services\ReportGenerationService;
use Modules\ActivityReport\Infrastructure\Services\ReportSettingsService;
use Modules\ActivityReport\Infrastructure\Services\ReportTextsService;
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
        $this->app->bind(DraftRepositoryInterface::class, EloquentDraftRepository::class);
        $this->app->bind(ReviewRepositoryInterface::class, EloquentDraftRepository::class);
        $this->app->bind(ActivityReviewServiceInterface::class, ActivityReviewService::class);
        $this->app->bind(TextsRepositoryInterface::class, EloquentTextsRepository::class);
        $this->app->bind(ReportTextsServiceInterface::class, ReportTextsService::class);
        $this->app->bind(ReportSettingsServiceInterface::class, ReportSettingsService::class);
        $this->app->bind(ReportClosingServiceInterface::class, ReportClosingService::class);
        $this->app->bind(EditionContentsServiceInterface::class, EditionContentsService::class);
        $this->app->bind(ActivityReportServiceInterface::class, ActivityReportService::class);
        $this->app->bind(DraftGeneratorInterface::class, DraftGenerator::class);
        $this->app->bind(ReportGenerationServiceInterface::class, ReportGenerationService::class);
    }

    public function boot(): void
    {
        parent::boot();

        if ($this->app->runningInConsole()) {
            $this->commands([ReleaseAbandonedGenerationsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command(ReleaseAbandonedGenerationsCommand::class)->everyFiveMinutes()->withoutOverlapping(10);
        });
    }

    /**
     * Figures and the public titles of activities. Whoever took part is only counted while a report
     * is generated, and nothing of it is kept.
     */
    public function keepsNoPersonalData(): bool
    {
        return true;
    }

    /**
     * @return array<class-string, class-string>
     */
    public function registerPolicies(): array
    {
        return [ActivityReportModel::class => ActivityReportPolicy::class];
    }

    /**
     * @return array<class-string<Page>>
     */
    public function registerFilamentPages(): array
    {
        return [ActivityReportSettingsPage::class];
    }

    public function getSettingsPage(): string
    {
        return ActivityReportSettingsPage::class;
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
