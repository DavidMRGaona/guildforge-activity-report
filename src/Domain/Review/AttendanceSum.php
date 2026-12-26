<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

use Modules\ActivityReport\Domain\Draft\AttendanceFigures;

/**
 * The attendances of several activities together, added up only by ReviewedDraft. The ones that are not
 * known are told in `withoutAttendance` and not added, and when none is known there is no sum, never a 0.
 */
final readonly class AttendanceSum
{
    private function __construct(
        public int $activities,
        public ?int $attendances,
        public ?int $members,
        public ?int $nonMembers,
        public ?int $noData,
        public ?int $guestAttendances,
        public int $withoutAttendance,
    ) {}

    /**
     * @param  list<AttendanceFigures>  $attendances
     */
    public static function of(array $attendances): self
    {
        $known = array_values(array_filter($attendances, static fn (AttendanceFigures $attendance): bool => $attendance->isKnown()));
        $noneKnown = $attendances !== [] && $known === [];
        $sum = static fn (string $figure): ?int => $noneKnown ? null : (int) array_sum(array_column($known, $figure));

        return new self(
            count($attendances),
            $sum('total'),
            $sum('members'),
            $sum('nonMembers'),
            $sum('noData'),
            $sum('guests'),
            count($attendances) - count($known),
        );
    }

    /**
     * Whether of nobody it is known if they were a member, which makes a 0 of members no figure at all
     */
    public function isSplitUnknown(): bool
    {
        return (int) $this->attendances > 0 && $this->noData === $this->attendances;
    }
}
