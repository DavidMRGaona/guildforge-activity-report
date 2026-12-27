<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\ValueObjects;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Modules\ActivityReport\Domain\Exceptions\InvalidReportPeriodException;

/**
 * The days a report covers, first and last included. Calendar days, not instants: they mean the
 * same whatever the zone, so both are kept at midnight in UTC only to be compared.
 */
final readonly class ReportPeriod
{
    private function __construct(
        public DateTimeImmutable $startsOn,
        public DateTimeImmutable $endsOn,
    ) {
        if ($endsOn < $startsOn) {
            throw InvalidReportPeriodException::endsBeforeItStarts();
        }
    }

    /**
     * @param  string  $startsOn  `Y-m-d`
     * @param  string  $endsOn  `Y-m-d`
     *
     * @throws InvalidReportPeriodException
     */
    public static function fromDays(string $startsOn, string $endsOn): self
    {
        return new self(self::day($startsOn), self::day($endsOn));
    }

    /**
     * The day each date says in its own zone
     *
     * @throws InvalidReportPeriodException
     */
    public static function between(DateTimeInterface $startsOn, DateTimeInterface $endsOn): self
    {
        return self::fromDays($startsOn->format('Y-m-d'), $endsOn->format('Y-m-d'));
    }

    /**
     * The twelve months that start in a month (1-12) of a year
     */
    public static function fiscalYear(int $year, int $startMonth = 1): self
    {
        $startsOn = self::day(sprintf('%04d-%02d-01', $year, $startMonth));

        return new self($startsOn, $startsOn->modify('+1 year -1 day'));
    }

    /**
     * The fiscal year a day is in, when they start in a month (1-12)
     */
    public static function fiscalYearOf(DateTimeInterface $day, int $startMonth): self
    {
        return self::fiscalYear((int) $day->format('Y') - ((int) $day->format('n') < $startMonth ? 1 : 0), $startMonth);
    }

    /**
     * Whether they share a day: one may start the day after the other ends
     */
    public function overlaps(self $other): bool
    {
        return $this->startsOn <= $other->endsOn && $other->startsOn <= $this->endsOn;
    }

    public function equals(self $other): bool
    {
        return $this->startsOn == $other->startsOn && $this->endsOn == $other->endsOn;
    }

    /**
     * «2026», or «2026-2027» when it crosses into another year
     */
    public function suggestedFiscalYear(): string
    {
        $first = $this->startsOn->format('Y');
        $last = $this->endsOn->format('Y');

        return $first === $last ? $first : $first.'-'.$last;
    }

    private static function day(string $day): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('UTC'));

        // PHP rolls 30 February over to March instead of refusing it
        if (! $date instanceof DateTimeImmutable || $date->format('Y-m-d') !== $day) {
            throw InvalidReportPeriodException::unreadableDay();
        }

        return $date;
    }
}
