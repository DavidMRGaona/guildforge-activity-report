<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Support;

use DateTimeInterface;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

/**
 * Reports written straight to the table, in any status, whatever the service allows.
 */
trait CreatesActivityReports
{
    protected function report(string $fiscalYear = '2026', ?string $startsOn = null, ?string $endsOn = null, ReportStatus $status = ReportStatus::Draft, DateTimeInterface|string|null $generatedAt = null): ActivityReportModel
    {
        $report = new ActivityReportModel;
        $report->forceFill([
            'fiscal_year' => $fiscalYear,
            'starts_on' => $startsOn ?? $fiscalYear.'-01-01',
            'ends_on' => $endsOn ?? $fiscalYear.'-12-31',
            'status' => $status,
            'generated_at' => $generatedAt,
        ])->save();

        return $report->refresh();
    }
}
