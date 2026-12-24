<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\PeriodActivities\AttendanceBasis;

/**
 * How many people attended, told apart in members of the association that day, non-members and those
 * of whom it is not known. The three always add up to the total. `guests` are the non-members without
 * an account, who cannot be told apart from one activity to another; `unidentified` are, of the no
 * data, the ones who are no account either. `leastPeople` is how many different people there were for
 * sure, which in an event may be fewer than the total (DistinctPeople). `modules` are the ones that
 * could tell people of an event when it was read. When the attendance is not known every figure is null, never a 0, and
 * the notice says why.
 */
final readonly class AttendanceFigures
{
    /**
     * @param  list<string>  $modules
     */
    private function __construct(
        public AttendanceBasis $basis,
        public ?int $total,
        public ?int $members,
        public ?int $nonMembers,
        public ?int $noData,
        public ?int $guests,
        public ?int $unidentified,
        public ?int $leastPeople,
        public ?AttendanceNotice $notice,
        public array $modules = [],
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

        $total = $members + $nonMembers + $noData;

        return new self($basis, $total, $members, $nonMembers, $noData, $people->guests, $people->unidentified, $total, null);
    }

    /**
     * Those of an event, which may count somebody more than once
     *
     * @param  list<string>  $modules  the ones that run and could tell people of it
     */
    public function ofEvent(int $leastPeople, array $modules): self
    {
        return clone ($this, ['leastPeople' => $leastPeople, 'modules' => $modules]);
    }

    public static function unknown(AttendanceNotice $why): self
    {
        return new self(AttendanceBasis::Unknown, null, null, null, null, null, null, null, $why);
    }

    /**
     * As they were stored
     *
     * @param  list<string>  $modules
     */
    public static function restore(
        AttendanceBasis $basis,
        ?int $total,
        ?int $members,
        ?int $nonMembers,
        ?int $noData,
        ?int $guests,
        ?int $unidentified,
        ?int $leastPeople,
        ?AttendanceNotice $notice,
        array $modules,
    ): self {
        return new self($basis, $total, $members, $nonMembers, $noData, $guests, $unidentified, $leastPeople, $notice, $modules);
    }

    /**
     * @phpstan-assert-if-true int $this->total
     */
    public function isKnown(): bool
    {
        return $this->total !== null;
    }

    /**
     * The same figures, said to be the ones of an earlier generation and why
     */
    public function fromEarlier(AttendanceNotice $why): self
    {
        return clone ($this, ['notice' => $why]);
    }

    public function isFromEarlier(): bool
    {
        return $this->notice === AttendanceNotice::Earlier || $this->notice === AttendanceNotice::ModuleMissing;
    }
}
