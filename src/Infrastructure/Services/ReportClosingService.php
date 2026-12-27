<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Services;

use App\Application\Services\TimezoneServiceInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\ActivityReport\Application\Services\ReportClosingServiceInterface;
use Modules\ActivityReport\Domain\Closing\ClosingBlocker;
use Modules\ActivityReport\Domain\Closing\ClosingProspect;
use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\ReportChangedException;
use Modules\ActivityReport\Domain\Exceptions\ReportNotReadyException;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\ReviewRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\TextsRepositoryInterface;

/**
 * Whoever writes anything of a report holds its row first, so once it is closed under that lock nothing
 * that was on its way gets in.
 */
final readonly class ReportClosingService implements ReportClosingServiceInterface
{
    public function __construct(
        private ActivityReportRepositoryInterface $reports,
        private TextsRepositoryInterface $texts,
        private ReviewRepositoryInterface $reviews,
        private TimezoneServiceInterface $timezones,
    ) {}

    public function prospect(string $reportId): ClosingProspect
    {
        return $this->prospectOf($this->reports->find($reportId) ?? throw ActivityReportNotFoundException::withId($reportId));
    }

    public function close(string $reportId, string $version): void
    {
        DB::transaction(function () use ($reportId, $version): void {
            $report = $this->reports->findForUpdate($reportId) ?? throw ActivityReportNotFoundException::withId($reportId);
            $report->close(Carbon::now()->toDateTimeImmutable());
            $prospect = $this->prospectOf($report);

            if ($prospect->version !== $version) {
                throw ReportChangedException::sinceItWasRead($reportId);
            }

            if ($prospect->blocker instanceof ClosingBlocker) {
                throw ReportNotReadyException::because($prospect->blocker);
            }

            // The ones the version tells, which are the ones the dialog said
            $this->reviews->deleteGone($reportId, $prospect->reviewed);
            $this->reviews->forgetWhatTheWebWrote($prospect->reviewed);

            $this->reports->saveStatus($report);
        });
    }

    public function reopen(string $reportId): void
    {
        DB::transaction(function () use ($reportId): void {
            $report = $this->reports->findForUpdate($reportId) ?? throw ActivityReportNotFoundException::withId($reportId);
            $report->reopen();
            $this->reports->saveStatus($report);
        });
    }

    /**
     * The revisions are read before what they are of: if somebody writes in between, the version is the old
     * one and nothing is closed with it
     */
    private function prospectOf(ActivityReport $report): ClosingProspect
    {
        return ClosingProspect::of(
            $report,
            $this->texts->of($report->id),
            $this->reviews->report($report->id),
            $this->timezones->displayDayRange($report->period->endsOn->format('Y-m-d'))[1],
            Carbon::now()->toDateTimeImmutable(),
        );
    }
}
