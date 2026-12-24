<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Services;

use App\Application\Services\TimezoneServiceInterface;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\ActivityReport\Application\DTOs\ActivityByHandDTO;
use Modules\ActivityReport\Application\DTOs\ActivityReviewDTO;
use Modules\ActivityReport\Application\Services\ActivityReviewServiceInterface;
use Modules\ActivityReport\Domain\Draft\ActivityFacts;
use Modules\ActivityReport\Domain\Draft\ActivityKey;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\AttendanceFigures;
use Modules\ActivityReport\Domain\Draft\AttendanceNotice;
use Modules\ActivityReport\Domain\Draft\ReportActivity;
use Modules\ActivityReport\Domain\Draft\VolunteerFigures;
use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\Exceptions\ActivityChangedException;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\InvalidCorrectionException;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\ReviewRepositoryInterface;
use Modules\ActivityReport\Domain\Review\AttendanceCorrection;
use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\CorrectionProblem;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Domain\Review\Placement;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Domain\Review\ReviewedReport;

/**
 * Every write holds the row of the report first and reads after, so of two people at once the second
 * waits and then finds another version, and none is written while the report is being generated.
 */
final readonly class ActivityReviewService implements ActivityReviewServiceInterface
{
    public function __construct(
        private ActivityReportRepositoryInterface $reports,
        private ReviewRepositoryInterface $reviews,
        private TimezoneServiceInterface $timezones,
    ) {}

    public function report(string $reportId): ReviewedReport
    {
        return $this->reviews->report($reportId);
    }

    public function version(string $reportId, string $activityId): ?string
    {
        $activity = $this->reviews->report($reportId)->activity($activityId);
        $report = $this->reports->find($reportId);

        return $activity instanceof ReviewedActivity && $report instanceof ActivityReport ? $this->versionOf($report, $activity) : null;
    }

    public function correct(string $reportId, string $activityId, string $version, ActivityReviewDTO $data): void
    {
        $this->review($reportId, $activityId, $version, static function (ReviewedActivity $activity) use ($activityId, $data): BoardReview {
            if ($activity->isByHand()) {
                throw ActivityChangedException::sinceItWasRead($activityId);
            }

            return $activity->review->corrected($data->corrections, $data->inExternal, $data->inMembers, $activity->web);
        });
    }

    public function hide(string $reportId, string $activityId, string $version, bool $hidden = true): void
    {
        $this->review($reportId, $activityId, $version, static fn (ReviewedActivity $activity): BoardReview => $activity->review->hidden($hidden));
    }

    public function keep(string $reportId, string $activityId, string $version, bool $kept = true): void
    {
        $this->review($reportId, $activityId, $version, static fn (ReviewedActivity $activity): BoardReview => $activity->canBeKept()
            ? $activity->review->kept($kept)
            : throw ActivityChangedException::sinceItWasRead($activityId));
    }

    public function addByHand(string $reportId, ActivityByHandDTO $data): string
    {
        return $this->whileHolding($reportId, function (ActivityReport $report) use ($data): string {
            $id = Str::uuid7()->toString();
            $this->writeByHand($report, $id, $data, new BoardReview);

            return $id;
        });
    }

    public function changeByHand(string $reportId, string $activityId, string $version, ActivityByHandDTO $data): void
    {
        $this->whileHolding($reportId, function (ActivityReport $report) use ($activityId, $version, $data): void {
            $this->writeByHand($report, $activityId, $data, $this->byHand($report, $activityId, $version)->review);
        });
    }

    public function deleteByHand(string $reportId, string $activityId, string $version): void
    {
        $this->whileHolding($reportId, function (ActivityReport $report) use ($activityId, $version): void {
            $this->byHand($report, $activityId, $version);
            $this->reviews->deleteByHand($activityId);
        });
    }

    /**
     * @param  Closure(ReviewedActivity): BoardReview  $change
     */
    private function review(string $reportId, string $activityId, string $version, Closure $change): void
    {
        $this->whileHolding($reportId, function (ActivityReport $report) use ($activityId, $version, $change): void {
            $review = $change($this->activity($report, $activityId, $version));
            $this->reviews->saveReview($activityId, $review);

            // Where it is shown may have changed with it, and the ones around it too
            $reviewed = $this->reviews->report($report->id);
            $this->reviews->arrange($report->id, $reviewed);
            $placement = $reviewed->activity($activityId)?->placement();

            if ($placement instanceof Placement && $placement !== $review->placement) {
                $this->reviews->saveReview($activityId, $review->placed($placement));
            }
        });
    }

    private function writeByHand(ActivityReport $report, string $id, ActivityByHandDTO $data, BoardReview $before): void
    {
        $day = $this->timezones->toDisplay($data->startsAt)->format('Y-m-d');

        if ($day < $report->period->startsOn->format('Y-m-d') || $day > $report->period->endsOn->format('Y-m-d')) {
            throw InvalidCorrectionException::because(CorrectionProblem::OutOfPeriod);
        }

        if ($data->startsAt > Carbon::now()->toDateTimeImmutable()) {
            throw InvalidCorrectionException::because(CorrectionProblem::StillToCome);
        }

        $values = $data->values->corrections;
        $nobodyKnows = AttendanceFigures::unknown(AttendanceNotice::NotKnown);

        $this->reviews->saveByHand($report->id, $id, new ReportActivity(
            new ActivityFacts(
                key: new ActivityKey(ActivityKey::BY_HAND, $id),
                kind: $data->kind,
                title: (string) $values->title,
                startsAt: $data->startsAt,
                endsAt: $data->endsAt,
                place: $values->place,
                memberCents: $values->memberCents,
                nonMemberCents: $values->nonMemberCents,
                access: $values->access,
            ),
            ActivityState::Current,
            $values->attendance instanceof AttendanceCorrection ? $nobodyKnows->correctedTo($values->attendance) : $nobodyKnows,
            new VolunteerFigures($values->volunteers, own: $values->volunteers),
        ));

        // Its values are the activity itself: the only thing said over it is what the web would not give
        $this->reviews->saveReview($id, $before->written(new Corrections(description: $values->description), $data->values->inExternal, $data->values->inMembers));
    }

    private function byHand(ActivityReport $report, string $activityId, string $version): ReviewedActivity
    {
        $activity = $this->activity($report, $activityId, $version);

        return $activity->isByHand() ? $activity : throw ActivityChangedException::sinceItWasRead($activityId);
    }

    private function activity(ActivityReport $report, string $activityId, string $version): ReviewedActivity
    {
        $activity = $this->reviews->report($report->id)->activity($activityId);

        return $activity instanceof ReviewedActivity && $this->versionOf($report, $activity) === $version
            ? $activity
            : throw ActivityChangedException::sinceItWasRead($activityId);
    }

    /**
     * Generated again, what the web says of it may be another thing than what was corrected
     */
    private function versionOf(ActivityReport $report, ReviewedActivity $activity): string
    {
        return $activity->review->revision.' '.$report->generatedAt?->getTimestamp();
    }

    /**
     * @template T
     *
     * @param  Closure(ActivityReport): T  $write
     * @return T
     */
    private function whileHolding(string $reportId, Closure $write): mixed
    {
        return DB::transaction(function () use ($reportId, $write): mixed {
            $report = $this->reports->findForUpdate($reportId) ?? throw ActivityReportNotFoundException::withId($reportId);
            $report->assertReviewable();

            return $write($report);
        });
    }
}
