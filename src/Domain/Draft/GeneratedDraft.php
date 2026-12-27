<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use DateTimeImmutable;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;

/**
 * Everything a generation stores: figures and what has to be said about them, nobody's id
 */
final readonly class GeneratedDraft
{
    public function __construct(
        public ReportPeriod $period,
        public DateTimeImmutable $generatedAt,
        public Draft $draft,
        public MemberFigures $members,
        public ReadingNotes $notes,
        public InternalLife $internalLife,
    ) {}
}
