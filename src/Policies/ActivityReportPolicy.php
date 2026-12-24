<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Policies;

use App\Infrastructure\Authorization\Policies\AuthorizesWithPermissions;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

/**
 * Everything needs `activity-report.manage`, seeing the reports too. What their status allows is
 * asked here to show or hide, and enforced again by ActivityReportServiceInterface. They are
 * deleted one at a time.
 */
final class ActivityReportPolicy
{
    use AuthorizesWithPermissions;

    public function viewAny(UserModel $user): bool
    {
        return $this->authorize($user, ActivityReportPermissions::MANAGE);
    }

    public function view(UserModel $user, ActivityReportModel $report): bool
    {
        return $this->viewAny($user);
    }

    public function create(UserModel $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(UserModel $user, ActivityReportModel $report): bool
    {
        return $report->status->isEditable() && $this->viewAny($user);
    }

    /**
     * Neither a closed report nor one already being generated, unless that will never end
     */
    public function generate(UserModel $user, ActivityReportModel $report): bool
    {
        return $report->status !== ReportStatus::Closed && ! $report->isBeingGenerated() && $this->viewAny($user);
    }

    public function delete(UserModel $user, ActivityReportModel $report): bool
    {
        return $report->status->isDeletable() && $this->viewAny($user);
    }

    public function deleteAny(UserModel $user): bool
    {
        return false;
    }

    public function forceDelete(UserModel $user, ActivityReportModel $report): bool
    {
        return false;
    }

    public function restore(UserModel $user, ActivityReportModel $report): bool
    {
        return false;
    }
}
