<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * The totals of the report. Only the activities that count and stand on their own add to them.
 *
 * What is not known is said apart instead of passing for a 0: `attendances` adds the known ones and
 * `withoutAttendance` tells how many activities are missing from it, and it is null when none is
 * known. The different people and volunteers are always «at least» (DistinctPeople), and next to them go
 * how many times people without an account attended or ran an activity; `partial` when some activity was
 * not read this time, so whoever took part in it could not be compared with the rest, and `mixed` when
 * some attendances are checked and others are only registrations. `apart` tells
 * how many activities are kept without counting (gone, put off, out of the period), never the ones of
 * a source that did not answer: those still count.
 */
final readonly class DraftTotals
{
    public function __construct(
        public int $activities,
        public ?int $attendances,
        public ?int $members,
        public ?int $nonMembers,
        public ?int $noData,
        public int $withoutAttendance,
        public ?int $guestAttendances,
        public ?int $people,
        public ?int $volunteers,
        public int $guestVolunteers,
        public int $withoutVolunteers,
        public bool $partial,
        public bool $mixed,
        public int $upcoming,
        public int $apart,
    ) {}
}
