<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

use Modules\ActivityReport\Domain\Draft\ReportActivity;

/**
 * What the board may correct of an activity. The value the web gave then is kept by this name, so a
 * later change of the web can be told. Stored: values never change.
 */
enum CorrectedField: string
{
    case Title = 'title';
    case Place = 'place';
    case Attendance = 'attendance';
    case Volunteers = 'volunteers';
    case Access = 'access';
    case MemberPrice = 'member_price';
    case NonMemberPrice = 'non_member_price';

    /**
     * What the web says of it, as it is kept to be compared
     *
     * @return int|string|list<int|null>|null
     */
    public function webValue(ReportActivity $activity): int|string|array|null
    {
        return match ($this) {
            self::Title => $activity->facts->title,
            self::Place => $activity->facts->place,
            self::Attendance => [$activity->attendance->total, $activity->attendance->members, $activity->attendance->nonMembers, $activity->attendance->noData],
            self::Volunteers => $activity->volunteers->count,
            self::Access => $activity->facts->access?->value,
            self::MemberPrice => $activity->facts->memberCents,
            self::NonMemberPrice => $activity->facts->nonMemberCents,
        };
    }
}
