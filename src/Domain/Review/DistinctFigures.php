<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

/**
 * How many different people and volunteers an edition had when the report was generated, the only time
 * they can be told apart. `partial` when of some activity only the figure was known, not who they were.
 */
final readonly class DistinctFigures
{
    public function __construct(
        public ?int $people = null,
        public ?int $volunteers = null,
        public bool $partial = false,
    ) {}
}
