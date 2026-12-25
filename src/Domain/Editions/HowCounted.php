<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Editions;

use App\Domain\PeriodActivities\AttendanceBasis;
use Modules\ActivityReport\Domain\Review\AttendanceCorrection;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;

/**
 * Where the attendance of an activity comes from
 */
enum HowCounted: string
{
    case Attended = 'attended';
    case Registered = 'registered';
    case ByTheBoard = 'by_the_board';
    case Unknown = 'unknown';

    public static function of(ReviewedActivity $activity): self
    {
        return match (true) {
            ! $activity->attendance->isKnown() => self::Unknown,
            $activity->isByHand(), $activity->review->corrections->attendance instanceof AttendanceCorrection => self::ByTheBoard,
            $activity->attendance->basis === AttendanceBasis::ConfirmedRegistrations => self::Registered,
            default => self::Attended,
        };
    }
}
