<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

/**
 * The totals of an edition with what the board says now. Only the activities that go in it and stand on
 * their own add to them.
 *
 * What is not known is said apart instead of passing for a 0: `attendances` adds the known ones and
 * `withoutAttendance` tells how many activities are missing from it, and it is null when none is known.
 * The different people and volunteers are always «at least» (DistinctPeople), and next to them go how many
 * times people without an account attended or ran an activity, when it is known. `partial` when of some
 * activity only the figure is known, `mixed` when some attendances are checked and others are only
 * registrations, and `outdated` when the board changed something since the report was generated that may
 * change them: they are still true, but may fall short until it is generated again.
 */
final readonly class EditionTotals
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
        public bool $outdated,
    ) {}
}
