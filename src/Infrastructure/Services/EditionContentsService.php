<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Services;

use App\Application\Services\TimezoneServiceInterface;
use Illuminate\Support\Facades\DB;
use Modules\ActivityReport\Application\Services\EditionContentsServiceInterface;
use Modules\ActivityReport\Domain\Closing\ClosingBlocker;
use Modules\ActivityReport\Domain\Draft\GeneratedNotes;
use Modules\ActivityReport\Domain\Editions\EditionContents;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\ReportNotReadyException;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\DraftRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\ReviewRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\TextsRepositoryInterface;
use Modules\ActivityReport\Domain\Review\Edition;

/**
 * Whoever writes anything of a report holds its row, so while it is read here nobody does and what comes
 * out is all of one version.
 */
final readonly class EditionContentsService implements EditionContentsServiceInterface
{
    public function __construct(
        private ActivityReportRepositoryInterface $reports,
        private DraftRepositoryInterface $drafts,
        private ReviewRepositoryInterface $reviews,
        private TextsRepositoryInterface $texts,
        private TimezoneServiceInterface $timezones,
    ) {}

    public function of(string $reportId, Edition $edition): EditionContents
    {
        return DB::transaction(function () use ($reportId, $edition): EditionContents {
            $report = $this->reports->findForReading($reportId) ?? throw ActivityReportNotFoundException::withId($reportId);
            $generated = $this->drafts->notes($reportId);
            $reviewed = $this->reviews->report($reportId);
            $blocker = ClosingBlocker::ofPeriods($reviewed->period, $report->period);

            if (! $generated instanceof GeneratedNotes || $blocker instanceof ClosingBlocker) {
                throw ReportNotReadyException::because($blocker ?? ClosingBlocker::NeverGenerated);
            }

            return EditionContents::of(
                $report,
                $reviewed,
                $this->texts->of($reportId),
                $generated->members,
                $generated->notes,
                $generated->internalLife,
                $edition,
                $this->timezones->displayDayRange($report->period->endsOn->format('Y-m-d'))[1],
                $this->timezones->displayTimezone(),
            );
        });
    }
}
