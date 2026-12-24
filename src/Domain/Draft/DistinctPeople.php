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
 * Nobody is twice in a game, a session or a tournament, so each is a group with everybody in it. An
 * event joins several, and somebody may be in it more than once: it counts with `leastOfEvent()`.
 * A group whose accounts are no longer at hand counts with its figure alone (`atLeast()`).
 */
final class DistinctPeople
{
    /** @var array<string, true> */
    private array $accounts = [];

    private int $largestGroup = 0;

    /**
     * How many different people there were for sure in an event. The same guest may be at several of its
     * games, or at one of them with an account; they are told to be one by the address, which not every
     * guest gave and which is erased in time. So it is the largest of its accounts, its guests with an
     * address and its busiest activity, never their sum nor the ones nobody can identify.
     */
    public static function leastOfEvent(People $event, int $busiestWithin): int
    {
        return min($event->count(), max(count($event->accounts), $event->guests, $busiestWithin));
    }

    /**
     * A group where nobody is twice
     */
    public function add(People $people): void
    {
        $this->addAccounts($people);
        $this->atLeast($people->count());
    }

    public function addAccounts(People $people): void
    {
        foreach ($people->accounts as $account) {
            $this->accounts[$account] = true;
        }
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
