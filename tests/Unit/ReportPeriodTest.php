<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use Modules\ActivityReport\Domain\Exceptions\InvalidReportPeriodException;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReportPeriodTest extends TestCase
{
    public function test_it_keeps_both_days(): void
    {
        $period = ReportPeriod::fromDays('2026-01-01', '2026-12-31');

        $this->assertSame('2026-01-01', $period->startsOn->format('Y-m-d'));
        $this->assertSame('2026-12-31', $period->endsOn->format('Y-m-d'));
    }

    public function test_it_may_last_a_single_day_but_not_end_before_it_starts(): void
    {
        $this->assertSame('2026-03-01', ReportPeriod::fromDays('2026-03-01', '2026-03-01')->endsOn->format('Y-m-d'));

        $this->expectException(InvalidReportPeriodException::class);
        ReportPeriod::fromDays('2026-03-02', '2026-03-01');
    }

    #[DataProvider('unreadableDays')]
    public function test_it_refuses_a_day_that_is_not_a_calendar_day(string $day): void
    {
        $this->expectException(InvalidReportPeriodException::class);
        ReportPeriod::fromDays($day, '2026-12-31');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unreadableDays(): array
    {
        return [
            'blank' => [''],
            'words' => ['ayer'],
            'a day that does not exist' => ['2026-02-30'],
            'another format' => ['01/01/2026'],
            'with a time' => ['2026-01-01 10:00:00'],
        ];
    }

    public function test_a_date_in_any_zone_keeps_the_day_it_says(): void
    {
        $period = ReportPeriod::between(
            new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('Asia/Tokyo')),
            new DateTimeImmutable('2026-12-31 23:59:59', new DateTimeZone('America/Los_Angeles')),
        );

        $this->assertSame(['2026-01-01', '2026-12-31'], [$period->startsOn->format('Y-m-d'), $period->endsOn->format('Y-m-d')]);
    }

    public function test_the_calendar_year_runs_from_january_to_december(): void
    {
        $period = ReportPeriod::fiscalYear(2026);

        $this->assertSame(['2026-01-01', '2026-12-31'], [$period->startsOn->format('Y-m-d'), $period->endsOn->format('Y-m-d')]);
    }

    /**
     * @param  array{string, string}  $other
     */
    #[DataProvider('neighbours')]
    public function test_two_periods_overlap_when_they_share_a_day(array $other, bool $overlaps): void
    {
        $year = ReportPeriod::fiscalYear(2026);
        $period = ReportPeriod::fromDays(...$other);

        $this->assertSame($overlaps, $year->overlaps($period));
        $this->assertSame($overlaps, $period->overlaps($year));
    }

    /**
     * @return array<string, array{array{string, string}, bool}>
     */
    public static function neighbours(): array
    {
        return [
            'the year before' => [['2025-01-01', '2025-12-31'], false],
            'the year after' => [['2027-01-01', '2027-12-31'], false],
            'ends on its first day' => [['2025-01-01', '2026-01-01'], true],
            'starts on its last day' => [['2026-12-31', '2027-12-30'], true],
            'the same' => [['2026-01-01', '2026-12-31'], true],
            'inside' => [['2026-03-01', '2026-03-31'], true],
            'around' => [['2025-06-01', '2027-06-01'], true],
        ];
    }

    public function test_it_suggests_the_fiscal_year_it_covers(): void
    {
        $this->assertSame('2026', ReportPeriod::fiscalYear(2026)->suggestedFiscalYear());
        $this->assertSame('2026-2027', ReportPeriod::fromDays('2026-09-01', '2027-08-31')->suggestedFiscalYear());
    }

    /**
     * @param  array{string, string}  $expected
     */
    #[DataProvider('fiscalYears')]
    public function test_the_fiscal_year_of_a_day(string $day, int $startMonth, array $expected, string $name): void
    {
        $period = ReportPeriod::fiscalYearOf(new DateTimeImmutable($day), $startMonth);

        $this->assertSame($expected, [$period->startsOn->format('Y-m-d'), $period->endsOn->format('Y-m-d')]);
        $this->assertSame($name, $period->suggestedFiscalYear());
    }

    /**
     * @return array<string, array{string, int, array{string, string}, string}>
     */
    public static function fiscalYears(): array
    {
        return [
            'January, the first day' => ['2026-01-01', 1, ['2026-01-01', '2026-12-31'], '2026'],
            'January, the last day' => ['2026-12-31', 1, ['2026-01-01', '2026-12-31'], '2026'],
            'September, the day before' => ['2026-08-31', 9, ['2025-09-01', '2026-08-31'], '2025-2026'],
            'September, the first day' => ['2026-09-01', 9, ['2026-09-01', '2027-08-31'], '2026-2027'],
            'March, up to a leap day' => ['2028-02-29', 3, ['2027-03-01', '2028-02-29'], '2027-2028'],
            'December' => ['2026-11-30', 12, ['2025-12-01', '2026-11-30'], '2025-2026'],
        ];
    }
}
