<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * What a generation left said of the report as a whole, apart from its activities
 */
final readonly class GeneratedNotes
{
    /**
     * @param  InternalLife|null  $internalLife  null when it was generated before there was any
     */
    public function __construct(
        public MemberFigures $members,
        public ReadingNotes $notes,
        public ?InternalLife $internalLife,
    ) {}
}
