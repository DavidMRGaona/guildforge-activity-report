<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Services;

use App\Application\PeriodActivities\DTOs\PeriodActivitySourceResultDTO;
use App\Application\PeriodActivities\Services\PeriodActivitiesInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\ActivityReport\Application\DTOs\ActivityReportDataDTO;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Application\Services\ReportSettingsServiceInterface;
use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\PeriodOverlapsException;
use Modules\ActivityReport\Domain\Exceptions\UnusableSettingsException;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\TextsRepositoryInterface;
use Modules\ActivityReport\Domain\Settings\ReportSettings;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use Modules\ActivityReport\Domain\ValueObjects\FiscalYear;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\ReportPeriodLock;

final readonly class ActivityReportService implements ActivityReportServiceInterface
{
    public function __construct(
        private ActivityReportRepositoryInterface $reports,
        private ReportPeriodLock $periods,
        private TimezoneServiceInterface $timezones,
        private ReportSettingsServiceInterface $settings,
        private TextsRepositoryInterface $texts,
        private PeriodActivitiesInterface $activities,
    ) {}

    public function proposedPeriod(): ReportPeriod
    {
        $startMonth = $this->startMonth();
        $underWay = ReportPeriod::fiscalYearOf($this->timezones->today(), $startMonth);
        $over = ReportPeriod::fiscalYearOf($underWay->startsOn->modify('-1 day'), $startMonth);

        if ($this->isFree($over) && $this->mayHaveActivities($over)) {
            return $over;
        }

        if ($this->isFree($underWay)) {
            return $underWay;
        }

        // Whoever holds days of the one under way ends in it or later
        $last = ReportPeriod::fiscalYearOf($this->reports->lastDay() ?? $underWay->endsOn, $startMonth);

        return ReportPeriod::fiscalYearOf($last->endsOn->modify('+1 day'), $startMonth);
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
            $introduction = $this->settings->current()->introduction;
            $this->reports->add($report);

            if ($introduction !== null) {
                $this->texts->save($report->id, new BoardTexts($introduction)->next(0));
            }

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
     * January while the settings are no good: the days are only offered, and creating the report is refused
     */
    private function startMonth(): int
    {
        try {
            return $this->settings->current()->startMonth;
        } catch (UnusableSettingsException) {
            return new ReportSettings()->startMonth;
        }
    }

    private function isFree(ReportPeriod $period): bool
    {
        return ! $this->reports->findOverlapping($period) instanceof ActivityReport;
    }

    /**
     * Whether the website had anything in it, or that cannot be known
     */
    private function mayHaveActivities(ReportPeriod $period): bool
    {
        $answer = $this->activities->activities(new ActivityPeriod(
            $this->timezones->displayDayRange($period->startsOn->format('Y-m-d'))[0],
            $this->timezones->displayDayRange($period->endsOn->format('Y-m-d'))[1],
        ));

        return ! $answer->isComplete() || array_any($answer->sources, static fn (PeriodActivitySourceResultDTO $source): bool => $source->activities !== []);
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
