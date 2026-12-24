<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * How many different people there are in several groups, as a figure that is never too high. Accounts
 * count once. People without one cannot be told apart from one group to another (the same guest may
 * come ten times), so of them only the largest group counts: at least that many are different. The
 * result is never below a figure already known for a single activity (`atLeast()`), for the ones whose
 * accounts are no longer at hand.
 */
final class DistinctPeople
{
    /** @var array<string, true> */
    private array $accounts = [];

    private int $withoutAccount = 0;

    private int $floor = 0;

    public function add(People $people): void
    {
        foreach ($people->accounts as $account) {
            $this->accounts[$account] = true;
        }

        $this->withoutAccount = max($this->withoutAccount, $people->withoutAccount());
    }

    public function atLeast(int $count): void
    {
        $this->floor = max($this->floor, $count);
    }

    public function count(): int
    {
        return max(count($this->accounts) + $this->withoutAccount, $this->floor);
    }

    /**
     * @return array<string, int>
     */
    public function __debugInfo(): array
    {
        return ['count' => $this->count()];
    }
}
