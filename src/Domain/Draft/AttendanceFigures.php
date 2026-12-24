<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\PeriodActivities\AttendanceBasis;

/**
 * How many people attended, told apart in members of the association that day, non-members and those
 * of whom it is not known. The three always add up to the total. `guests` are the non-members without
 * an account, who cannot be told apart from one activity to another. When the attendance is not known
 * every figure is null, never a 0, and the notice says why.
 */
final readonly class AttendanceFigures
{
    private function __construct(
        public AttendanceBasis $basis,
        public ?int $total,
        public ?int $members,
        public ?int $nonMembers,
        public ?int $noData,
        public ?int $guests,
        public ?AttendanceNotice $notice,
    ) {}

    /**
     * Guests are non-members; whoever cannot be identified is no data, never a non-member
     *
     * @param  callable(string): AssociationMembershipStatus  $statusOf  of an account, that day
     */
    public static function of(People $people, AttendanceBasis $basis, callable $statusOf): self
    {
        $members = 0;
        $nonMembers = $people->guests;
        $noData = $people->unidentified;

        foreach ($people->accounts as $account) {
            match ($statusOf($account)) {
                AssociationMembershipStatus::Member => $members++,
                AssociationMembershipStatus::NotMember => $nonMembers++,
                AssociationMembershipStatus::Unknown => $noData++,
            };
        }

        return new self($basis, $members + $nonMembers + $noData, $members, $nonMembers, $noData, $people->guests, null);
    }

    public static function unknown(AttendanceNotice $why): self
    {
        return new self(AttendanceBasis::Unknown, null, null, null, null, null, $why);
    }

    /**
     * As they were stored
     */
    public static function restore(AttendanceBasis $basis, ?int $total, ?int $members, ?int $nonMembers, ?int $noData, ?int $guests, ?AttendanceNotice $notice): self
    {
        return new self($basis, $total, $members, $nonMembers, $noData, $guests, $notice);
    }

    /**
     * @phpstan-assert-if-true int $this->total
     */
    public function isKnown(): bool
    {
        return $this->total !== null;
    }

    /**
     * The same figures, said to be the ones of an earlier generation
     */
    public function fromEarlier(): self
    {
        return clone ($this, ['notice' => AttendanceNotice::Earlier]);
    }
}
