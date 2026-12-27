<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use DateTimeImmutable;

/**
 * What a module counts and what became of it. The report knows no module: it says the names it is given.
 */
final readonly class InternalSource
{
    /**
     * @param  bool  $isRead  whether it answered in the last generation; if not, its totals are of an earlier one
     * @param  DateTimeImmutable|null  $readAt  when its totals were read
     * @param  list<InternalTotal>|null  $totals  null when it was never read for this period, which is no 0
     */
    public function __construct(
        public string $type,
        public string $label,
        public bool $isRead,
        public ?DateTimeImmutable $readAt,
        public ?array $totals,
    ) {}

    /**
     * One that could not be read now, with what it gave before
     *
     * @param  bool  $isOfThisPeriod  whether what it gave was of the same period: of another it would be something else
     */
    public static function unread(string $type, string $label, ?self $earlier, bool $isOfThisPeriod): self
    {
        $kept = $isOfThisPeriod ? $earlier : null;

        return new self(
            $type,
            // One that could not say its name is called by its type
            $label === $type ? $earlier->label ?? $label : $label,
            false,
            $kept?->readAt,
            $kept?->totals,
        );
    }
}
