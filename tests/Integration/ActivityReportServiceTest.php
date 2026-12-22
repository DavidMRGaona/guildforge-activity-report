<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;
use Modules\ActivityReport\Application\DTOs\ActivityReportDataDTO;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\InvalidFiscalYearException;
use Modules\ActivityReport\Domain\Exceptions\InvalidReportPeriodException;
use Modules\ActivityReport\Domain\Exceptions\PeriodOverlapsException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

final class ActivityReportServiceTest extends ModuleTestCase
{
    use CreatesActivityReports;

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    public function test_the_default_period_is_the_calendar_year_of_the_display_zone(): void
    {
        config(['app.display_timezone' => 'Europe/Madrid']);
        // Already 2027 in Madrid
        $this->travelTo(new DateTimeImmutable('2026-12-31 23:30:00', new DateTimeZone('UTC')));

        $period = $this->service()->defaultPeriod();

        $this->assertSame('2027-01-01', $period->startsOn->format('Y-m-d'));
        $this->assertSame('2027-12-31', $period->endsOn->format('Y-m-d'));
    }

    public function test_it_creates_a_draft(): void
    {
        $created = $this->service()->create(new ActivityReportDataDTO(' 2026 ', '2026-01-01', '2026-12-31'));

        $stored = ActivityReportModel::query()->sole();
        $this->assertSame($created->id, $stored->id);
        $this->assertTrue(Str::isUuid($stored->id));
        $this->assertSame('2026', $stored->fiscal_year);
        $this->assertSame('2026-01-01', $stored->starts_on->format('Y-m-d'));
        $this->assertSame('2026-12-31', $stored->ends_on->format('Y-m-d'));
        $this->assertSame(ReportStatus::Draft, $stored->status);
        $this->assertNull($stored->generated_at);
    }

    public function test_it_refuses_a_period_that_ends_before_it_starts(): void
    {
        $this->expectException(InvalidReportPeriodException::class);
        $this->service()->create(new ActivityReportDataDTO('2026', '2026-12-31', '2026-01-01'));
    }

    public function test_it_refuses_a_blank_fiscal_year(): void
    {
        $this->expectException(InvalidFiscalYearException::class);
        $this->service()->create(new ActivityReportDataDTO('  ', '2026-01-01', '2026-12-31'));
    }

    #[DataProvider('overlappingPeriods')]
    public function test_a_report_cannot_share_a_day_with_another(string $startsOn, string $endsOn): void
    {
        $existing = $this->report('2026');

        try {
            $this->service()->create(new ActivityReportDataDTO('Otra', $startsOn, $endsOn));
            $this->fail('It should be refused');
        } catch (PeriodOverlapsException $refused) {
            $this->assertSame($existing->id, $refused->other->id);
        }

        $this->assertSame(1, ActivityReportModel::query()->count());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function overlappingPeriods(): array
    {
        return [
            'the same' => ['2026-01-01', '2026-12-31'],
            'inside' => ['2026-03-01', '2026-03-31'],
            'around' => ['2025-06-01', '2027-06-01'],
            'ends on its first day' => ['2025-01-01', '2026-01-01'],
            'starts on its last day' => ['2026-12-31', '2027-12-30'],
        ];
    }

    #[DataProvider('everyStatus')]
    public function test_a_report_in_any_status_holds_its_period(ReportStatus $status): void
    {
        $this->report('2026', status: $status);

        $this->expectException(PeriodOverlapsException::class);
        $this->service()->create(new ActivityReportDataDTO('2026', '2026-01-01', '2026-12-31'));
    }

    /**
     * @return array<string, array{ReportStatus}>
     */
    public static function everyStatus(): array
    {
        return array_combine(
            array_map(static fn (ReportStatus $status): string => $status->value, ReportStatus::cases()),
            array_map(static fn (ReportStatus $status): array => [$status], ReportStatus::cases()),
        );
    }

    public function test_adjacent_periods_do_not_overlap(): void
    {
        $this->report('2026');

        $this->service()->create(new ActivityReportDataDTO('2025', '2025-01-01', '2025-12-31'));
        $this->service()->create(new ActivityReportDataDTO('2027', '2027-01-01', '2027-12-31'));

        $this->assertSame(3, ActivityReportModel::query()->count());
    }

    public function test_editing_a_report_does_not_collide_with_itself_but_does_with_the_others(): void
    {
        $this->report('2025');
        $report = $this->report('2026', generatedAt: '2026-12-01 10:00:00');

        $this->service()->update($report->id, new ActivityReportDataDTO('Curso 2026', '2026-02-01', '2026-12-31'));

        $report->refresh();
        $this->assertSame('Curso 2026', $report->fiscal_year);
        $this->assertSame('2026-02-01', $report->starts_on->format('Y-m-d'));
        $this->assertSame('2026-12-01 10:00:00', $report->generated_at?->format('Y-m-d H:i:s'));

        try {
            $this->service()->update($report->id, new ActivityReportDataDTO('Curso 2026', '2025-12-31', '2026-12-31'));
            $this->fail('It should be refused');
        } catch (PeriodOverlapsException $refused) {
            $this->assertSame('2025', $refused->other->fiscalYear->value);
        }

        $this->assertSame('2026-02-01', $report->refresh()->starts_on->format('Y-m-d'));
    }

    public function test_it_tells_the_report_a_period_would_overlap(): void
    {
        $report = $this->report('2026');

        $this->assertSame($report->id, $this->service()->overlapping(ReportPeriod::calendarYear(2026))?->id);
        $this->assertNull($this->service()->overlapping(ReportPeriod::calendarYear(2026), $report->id));
        $this->assertNull($this->service()->overlapping(ReportPeriod::calendarYear(2027)));
    }

    public function test_only_a_draft_is_edited(): void
    {
        foreach ([[ReportStatus::Generating, '2026'], [ReportStatus::Closed, '2025']] as [$status, $year]) {
            $report = $this->report($year, status: $status);

            try {
                $this->service()->update($report->id, new ActivityReportDataDTO('Otro', $year.'-01-01', $year.'-12-31'));
                $this->fail($status->value.' should be refused');
            } catch (ReportLockedException $refused) {
                $this->assertSame($status, $refused->status);
            }

            $this->assertSame($year, $report->refresh()->fiscal_year);
        }
    }

    public function test_it_deletes_a_draft_or_a_closed_report_but_not_one_being_generated(): void
    {
        $draft = $this->report('2024');
        $closed = $this->report('2025', status: ReportStatus::Closed);
        $generating = $this->report('2026', status: ReportStatus::Generating);

        $this->service()->delete($draft->id);
        $this->service()->delete($closed->id);

        try {
            $this->service()->delete($generating->id);
            $this->fail('It should be refused');
        } catch (ReportLockedException $refused) {
            $this->assertSame(ReportStatus::Generating, $refused->status);
        }

        $this->assertSame([$generating->id], ActivityReportModel::query()->pluck('id')->all());
    }

    public function test_a_report_that_is_gone_is_said_to_be(): void
    {
        $gone = (string) Str::uuid7();

        foreach ([
            fn () => $this->service()->update($gone, new ActivityReportDataDTO('2026', '2026-01-01', '2026-12-31')),
            fn () => $this->service()->delete($gone),
        ] as $call) {
            try {
                $call();
                $this->fail('It should not be found');
            } catch (ActivityReportNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function service(): ActivityReportServiceInterface
    {
        return $this->app->make(ActivityReportServiceInterface::class);
    }
}
