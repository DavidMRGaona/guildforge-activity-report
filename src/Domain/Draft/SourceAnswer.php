<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use DateTimeImmutable;

/**
 * A source of activities and what became of it
 */
final readonly class SourceAnswer
{
    /**
     * @param  string  $label  what it gives, as people read it
     * @param  DateTimeImmutable|null  $readAt  the last time it was read for this report, now or before
     */
    public function __construct(
        public string $type,
        public string $label,
        public SourceOutcome $outcome,
        public ?DateTimeImmutable $readAt,
    ) {}
}
