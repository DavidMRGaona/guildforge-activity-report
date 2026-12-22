<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Services;

use App\Application\Services\TimezoneServiceInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\ActivityReport\Application\DTOs\ActivityReportDataDTO;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\PeriodOverlapsException;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Domain\ValueObjects\FiscalYear;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\ReportPeriodLock;

final readonly class ActivityReportService implements ActivityReportServiceInterface
{
    public function __construct(
        private ActivityReportRepositoryInterface $reports,
        private ReportPeriodLock $periods,
        private TimezoneServiceInterface $timezones,
    ) {}

    public function defaultPeriod(): ReportPeriod
    {
        return ReportPeriod::calendarYear((int) $this->timezones->today()->format('Y'));
    }

    public function overlapping(ReportPeriod $period, ?string $exceptId = null): ?ActivityReport
    {
        return $this->reports->findOverlapping($period, $exceptId);
    }

    public function create(ActivityReportDataDTO $data): ActivityReport
    {
        $report = ActivityReport::draft(
            Str::uuid7()->toString(),
            FiscalYear::of($data->fiscalYear),
            ReportPeriod::fromDays($data->startsOn, $data->endsOn),
        );

        return DB::transaction(function () use ($report): ActivityReport {
            $this->periods->acquire();
            $this->assertFree($report->period);
            $this->reports->add($report);

            return $report;
        });
    }

    public function update(string $id, ActivityReportDataDTO $data): ActivityReport
    {
        $fiscalYear = FiscalYear::of($data->fiscalYear);
        $period = ReportPeriod::fromDays($data->startsOn, $data->endsOn);

        return DB::transaction(function () use ($id, $fiscalYear, $period): ActivityReport {
            $this->periods->acquire();
            $report = $this->reports->findForUpdate($id) ?? throw ActivityReportNotFoundException::withId($id);
            // The status first: a report that cannot be edited is refused for that, whatever its days
            $report->change($fiscalYear, $period);
            $this->assertFree($period, $id);
            $this->reports->save($report);

            return $report;
        });
    }

    public function delete(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $report = $this->reports->findForUpdate($id) ?? throw ActivityReportNotFoundException::withId($id);
            $report->assertDeletable();
            $this->reports->delete($id);
        });
    }

    /**
     * @throws PeriodOverlapsException
     */
    private function assertFree(ReportPeriod $period, ?string $exceptId = null): void
    {
        $other = $this->reports->findOverlapping($period, $exceptId);

        if ($other instanceof ActivityReport) {
            throw PeriodOverlapsException::with($other);
        }
    }
}
