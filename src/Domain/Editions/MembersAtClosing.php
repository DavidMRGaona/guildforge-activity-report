<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Editions;

use DateTimeImmutable;
use DateTimeZone;
use Modules\ActivityReport\Domain\Draft\MemberFigures;

/**
 * How many members the association had at the close, which is all that both editions say of them: how many
 * joined and left is internal (MemberMovement), so it is not here to be shown by mistake. Null when it is
 * not known.
 */
final readonly class MembersAtClosing
{
    /**
     * @param  DateTimeImmutable  $day  a day of the calendar, without a time
     * @param  list<array{from: int, to: int|null, count: int}>|null  $byAge
     */
    private function __construct(
        public ?int $count,
        public DateTimeImmutable $day,
        public ?array $byAge,
        public int $withoutAge,
    ) {}

    /**
     * @param  DateTimeImmutable  $lastDay  of the period
     */
    public static function of(MemberFigures $members, DateTimeImmutable $lastDay): self
    {
        return new self(
            $members->closing,
            $members->closing === null || $members->closingDay === null ? $lastDay : new DateTimeImmutable($members->closingDay, new DateTimeZone('UTC')),
            $members->closing === null ? null : $members->byAge,
            (int) $members->withoutAge,
        );
    }
}
