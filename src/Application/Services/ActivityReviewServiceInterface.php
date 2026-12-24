<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Application\Services;

use Modules\ActivityReport\Application\DTOs\ActivityByHandDTO;
use Modules\ActivityReport\Application\DTOs\ActivityReviewDTO;
use Modules\ActivityReport\Domain\Exceptions\ActivityChangedException;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\InvalidCorrectionException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Review\ReviewedReport;

/**
 * What the board says of the activities of a report: the only way it is written, and how the report reads
 * with it. Who may do it is decided by ActivityReportPolicy. Only a draft takes it, never while it is
 * being generated.
 *
 * Every change but adding one carries the `version` of the activity whoever writes had in front. If it is
 * another by then, nothing is saved and it is said.
 */
interface ActivityReviewServiceInterface
{
    /**
     * The report as it stands
     */
    public function report(string $reportId): ReviewedReport;

    /**
     * Which version of the activity this is: another once anybody writes about it or the report is
     * generated again. Null when it is no longer there.
     */
    public function version(string $reportId, string $activityId): ?string;

    /**
     * Writes over what the web says of an activity, all at once. What the web says now is what the board
     * has seen from then on.
     *
     * @throws ActivityChangedException
     * @throws ActivityReportNotFoundException
     * @throws ReportLockedException
     */
    public function correct(string $reportId, string $activityId, string $version, ActivityReviewDTO $data): void;

    /**
     * @return string the id of the activity
     *
     * @throws ActivityReportNotFoundException
     * @throws InvalidCorrectionException also when it did not start in the period, or is still to come
     * @throws ReportLockedException
     */
    public function addByHand(string $reportId, ActivityByHandDTO $data): string;

    /**
     * @throws ActivityChangedException
     * @throws ActivityReportNotFoundException
     * @throws InvalidCorrectionException also when it did not start in the period, or is still to come
     * @throws ReportLockedException
     */
    public function changeByHand(string $reportId, string $activityId, string $version, ActivityByHandDTO $data): void;

    /**
     * For good. Only one the board added: the ones of the web are hidden.
     *
     * @throws ActivityChangedException
     * @throws ActivityReportNotFoundException
     * @throws ReportLockedException
     */
    public function deleteByHand(string $reportId, string $activityId, string $version): void;

    /**
     * Out of both editions, or back to the ones it was in
     *
     * @throws ActivityChangedException
     * @throws ActivityReportNotFoundException
     * @throws ReportLockedException
     */
    public function hide(string $reportId, string $activityId, string $version, bool $hidden = true): void;

    /**
     * Makes one the web no longer gives count with what was last known of it, or stop counting
     *
     * @throws ActivityChangedException also when it is not one of those any more
     * @throws ActivityReportNotFoundException
     * @throws ReportLockedException
     */
    public function keep(string $reportId, string $activityId, string $version, bool $kept = true): void;
}
