<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use App\Domain\Authorization\Enums\AssociationMembershipStatus;

/**
 * Who was a member of the association on each day asked about, only while the figures are worked
 * out. An account nobody asked about, or whose answer could not be read, is unknown.
 */
final class MembershipBook
{
    /** @var array<string, array<string, AssociationMembershipStatus>> by day and account */
    private array $statuses = [];

    /**
     * @param  array<string, AssociationMembershipStatus>  $statuses  by account, in lower case
     */
    public function write(string $day, #[\SensitiveParameter] array $statuses): void
    {
        $this->statuses[$day] = [...$this->statuses[$day] ?? [], ...$statuses];
    }

    public function statusOf(string $account, string $day): AssociationMembershipStatus
    {
        return $this->statuses[$day][$account] ?? AssociationMembershipStatus::Unknown;
    }

    /**
     * @return array<string, int>
     */
    public function __debugInfo(): array
    {
        return ['days' => count($this->statuses)];
    }
}
