<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\PeriodActivities\AttendanceBasis;
use Modules\ActivityReport\Domain\Review\AttendanceCorrection;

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

    /**
     * As the board says. The people the web knew of are the same ones only while the total is the one of
     * the web; with another, who they were is not known, and everybody is one of the different people,
     * since the board counts each once. With only a total nobody is told apart: all are no data.
     */
    public function correctedTo(AttendanceCorrection $correction): self
    {
        $isSameTotal = $correction->total === $this->total;

        return new self(
            $this->basis,
            $correction->total,
            $correction->members ?? 0,
            $correction->nonMembers ?? 0,
            $correction->noData ?? $correction->total,
            // Guests are non-members, and whoever nobody can identify is no data: with fewer of those than
            // the web says, how many there were is not known
            $isSameTotal && (! $correction->hasSplit() || $this->guests <= $correction->nonMembers) ? $this->guests : null,
            $isSameTotal && (! $correction->hasSplit() || $this->unidentified <= $correction->noData) ? $this->unidentified : null,
            $isSameTotal ? $this->leastPeople : $correction->total,
            null,
            $this->modules,
        );
    }

    /**
     * Of an event the board says something of what it holds: its figure stays, but the least people it had
     * for sure may have come from there
     *
     * @param  self  $web  as the web tells them apart
     */
    public function withBusiest(int $busiestWithin, self $web): self
    {
        if ($web->total === null || $this->leastPeople === null) {
            return $this;
        }

        $accounts = $web->total - (int) $web->guests - (int) $web->unidentified;

        return clone ($this, ['leastPeople' => min($this->leastPeople, DistinctPeople::leastOf($web->total, $accounts, (int) $web->guests, $busiestWithin))]);
    }

    /**
     * Whether of nobody it is known if they were a member, which makes a 0 of members no figure at all
     */
    public function isSplitUnknown(): bool
    {
        return $this->total !== null && $this->total > 0 && $this->noData === $this->total;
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
