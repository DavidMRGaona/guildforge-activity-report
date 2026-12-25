<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

use Modules\ActivityReport\Domain\Draft\DistinctPeople;

/**
 * How many different people and volunteers an edition had when the report was generated, the only time
 * they can be told apart. `outdated` when something that was counted has been deleted since. `partial` when of some activity only the figure was known, not who they were.
 */
final readonly class DistinctFigures
{
    public function __construct(
        public ?int $people = null,
        public ?int $volunteers = null,
        public bool $partial = false,
        public bool $outdated = false,
    ) {}

    /**
     * Once an activity is deleted for good: nothing would be left to tell what it had added
     */
    public function without(Contribution $deleted): self
    {
        if ($deleted->toArray() === []) {
            return $this;
        }

        return clone ($this, [
            'people' => $this->people === null ? null : DistinctPeople::stillAtLeast($this->people, (int) $deleted->people, 0),
            'volunteers' => $this->volunteers === null ? null : DistinctPeople::stillAtLeast($this->volunteers, (int) $deleted->volunteers, 0),
            'outdated' => true,
        ]);
    }
}
