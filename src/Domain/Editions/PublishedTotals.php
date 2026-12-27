<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Editions;

use DateTimeImmutable;
use Modules\ActivityReport\Domain\Draft\InternalSource;
use Modules\ActivityReport\Domain\Draft\InternalTotal;

/**
 * What a module counts, as the members read it
 */
final readonly class PublishedTotals
{
    /**
     * @param  list<InternalTotal>|null  $totals  null when they could not be read, which is no 0
     * @param  DateTimeImmutable|null  $until  when they were read, if that was in an earlier generation and before the period was over
     */
    private function __construct(
        public string $label,
        public ?array $totals,
        public ?DateTimeImmutable $until,
    ) {}

    /**
     * @param  DateTimeImmutable  $end  the first instant after the period
     */
    public static function of(InternalSource $source, DateTimeImmutable $end): self
    {
        return new self($source->label, $source->totals, ! $source->isRead && $source->readAt < $end ? $source->readAt : null);
    }
}
