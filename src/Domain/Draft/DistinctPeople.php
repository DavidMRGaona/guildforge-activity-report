<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * How many different people there are in several groups, as a minimum that is always true: the larger of
 * the different accounts and the people of the largest group. Accounts and guests are never added up,
 * since a guest cannot be told apart from one group to another, nor from the account they may have
 * opened later. The one place where it is worked out: the people and the volunteers of a report, the
 * volunteers of an activity that holds others, and the players of a campaign.
 *
 * A group whose accounts are no longer at hand counts with its figure alone (`atLeast()`).
 */
final class DistinctPeople
{
    /** @var array<string, true> */
    private array $accounts = [];

    private int $largestGroup = 0;

    public function add(People $people): void
    {
        foreach ($people->accounts as $account) {
            $this->accounts[$account] = true;
        }

        $this->atLeast($people->count());
    }

    public function atLeast(int $count): void
    {
        $this->largestGroup = max($this->largestGroup, $count);
    }

    public function count(): int
    {
        return max(count($this->accounts), $this->largestGroup);
    }

    /**
     * @return array<string, int>
     */
    public function __debugInfo(): array
    {
        return ['count' => $this->count()];
    }
}
