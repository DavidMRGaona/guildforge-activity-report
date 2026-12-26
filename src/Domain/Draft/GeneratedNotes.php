<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * What a generation left said of the report as a whole, apart from its activities
 */
final readonly class GeneratedNotes
{
    public function __construct(
        public MemberFigures $members,
        public ReadingNotes $notes,
    ) {}
}
