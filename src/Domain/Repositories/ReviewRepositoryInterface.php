<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Repositories;

use Modules\ActivityReport\Domain\Draft\ReportActivity;
use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\ReviewedReport;

/**
 * What the board says of the activities of a report. Written in the transaction that holds the report's
 * row. A generation writes none of it.
 */
interface ReviewRepositoryInterface
{
    public function report(string $reportId): ReviewedReport;

    /**
     * On the row of the activity, which stays as the web gave it
     */
    public function saveReview(string $activityId, BoardReview $review): void;

    /**
     * One added by the board, new or changed, by the id of its row
     */
    public function saveByHand(string $reportId, string $activityId, ReportActivity $activity): void;

    /**
     * Writes which ones are shown within another, once the board made some count or stop counting
     */
    public function arrange(string $reportId, ReviewedReport $report): void;

    /**
     * Only one added by the board. What it had added to the different people goes with it.
     */
    public function deleteByHand(string $reportId, string $activityId): void;

    /**
     * For good, with what the board said of them: the ones that go on closing (ReviewedActivity::goesOnClosing), of the report as it
     * was read under the same lock. Nothing it tells changes.
     */
    public function deleteGone(string $reportId, ReviewedReport $report): void;

    /**
     * Takes out of `seen` the texts of the web: they are only to tell the board that something changed, and
     * nothing is told of a closed report. What the board says stays, with its version and its date.
     */
    public function forgetWhatTheWebWrote(ReviewedReport $report): void;
}
