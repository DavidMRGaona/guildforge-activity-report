<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Support;

use DateTimeImmutable;
use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;

/**
 * Every report is gone by the time the service reads it, as when somebody else deletes it meanwhile.
 */
final class VanishingReportRepository implements ActivityReportRepositoryInterface
{
    public function find(string $id): ?ActivityReport
    {
        return null;
    }

    public function findForUpdate(string $id): ?ActivityReport
    {
        return null;
    }

    public function findForReading(string $id): ?ActivityReport
    {
        return null;
    }

    public function findOverlapping(ReportPeriod $period, ?string $exceptId = null): ?ActivityReport
    {
        return null;
    }

    public function lastDay(): ?DateTimeImmutable
    {
        return null;
    }

    public function add(ActivityReport $report): void {}

    public function save(ActivityReport $report): void {}

    public function saveStatus(ActivityReport $report): void {}

    public function beingGenerated(): array
    {
        return [];
    }

    public function delete(string $id): void {}
}
