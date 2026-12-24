<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * How many people organized or ran an activity: null when it is not known, never a 0. `partial` when
 * there may have been more. The count of an activity that holds others takes whoever ran those too.
 * `own` is how many ran this one alone, so what it holds can stop counting later, and `guests` how many
 * of them had no account.
 */
final readonly class VolunteerFigures
{
    public function __construct(
        public ?int $count,
        public bool $partial = false,
        public ?int $own = null,
        public int $guests = 0,
    ) {}

    public function atLeast(?int $count): self
    {
        return clone ($this, ['count' => $count, 'partial' => true]);
    }
}
