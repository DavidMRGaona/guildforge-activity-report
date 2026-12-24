<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * How many people organized or ran an activity: null when it is not known, never a 0. `partial` when
 * there may have been more.
 */
final readonly class VolunteerFigures
{
    public function __construct(
        public ?int $count,
        public bool $partial = false,
    ) {}
}
