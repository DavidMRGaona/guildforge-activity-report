<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use Modules\ActivityReport\Tests\Support\WritesReportSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The days offered for a new report: the last fiscal year that is over, unless it has its report or the
 * website had nothing in it
 */
final class ProposedPeriodTest extends ModuleTestCase
{
    use CreatesActivityReports;
    use GeneratesReports;
    use WritesReportSettings;

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.display_timezone' => 'Europe/Madrid']);
        $this->travelTo($this->at('2027-01-10 10:00'));
        $this->fakeWeb();
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('2025', at: '2025-10-04 18:00'),
            $this->webGame('2026', at: '2026-03-14 18:00'),
        ]);
    }

    public function test_it_is_the_last_year_that_is_over(): void
    {
        $this->assertProposed('2026-01-01', '2026-12-31');
    }

    /**
     * «Today» is the one people read: in Madrid 2026 is over an hour before than in UTC
     */
    public function test_today_is_the_one_of_the_display_zone(): void
    {
        $this->travelTo(new DateTimeImmutable('2026-12-31 22:59:59', new DateTimeZone('UTC')));
        $this->assertProposed('2025-01-01', '2025-12-31');

        $this->travelTo(new DateTimeImmutable('2026-12-31 23:00:00', new DateTimeZone('UTC')));
        $this->assertProposed('2026-01-01', '2026-12-31');
    }

    public function test_it_follows_the_month_of_the_settings(): void
    {
        $this->storeSettings(['fiscal_year_start_month' => 9]);
        $this->assertProposed('2025-09-01', '2026-08-31', '2025-2026');

        $this->travelTo($this->at('2026-08-31 23:59'));
        $this->assertProposed('2024-09-01', '2025-08-31', '2024-2025', withActivityAt: '2025-01-01 10:00');
    }

    public function test_when_it_has_its_report_it_is_the_one_under_way(): void
    {
        $this->report('2026');

        $this->assertProposed('2027-01-01', '2027-12-31');
    }

    /**
     * An older year without a report is not offered: only the last one that is over
     */
    public function test_a_year_left_behind_is_not_offered(): void
    {
        $this->report('2024');
        $this->assertProposed('2026-01-01', '2026-12-31');
    }

    /**
     * The form would refuse it, whichever end it shares
     */
    #[DataProvider('partsOfTheYear')]
    public function test_when_another_report_holds_part_of_it_it_is_the_one_under_way(string $startsOn, string $endsOn): void
    {
        $this->report('Otra', $startsOn, $endsOn);

        $this->assertProposed('2027-01-01', '2027-12-31');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function partsOfTheYear(): array
    {
        return [
            'its first day' => ['2025-09-01', '2026-01-01'],
            'its last day' => ['2026-12-31', '2026-12-31'],
            'some days in the middle' => ['2026-05-01', '2026-05-31'],
        ];
    }

    public function test_when_both_have_theirs_it_is_the_first_whole_year_after_every_report(): void
    {
        $this->report('2026');
        $this->report('2027');
        $this->assertProposed('2028-01-01', '2028-12-31');

        // Ends halfway through 2029
        $this->report('Larga', '2028-01-01', '2029-06-30');
        $this->assertProposed('2030-01-01', '2030-12-31');
    }

    /**
     * After changing the month, both years may be taken in part
     */
    public function test_it_is_never_one_the_form_would_refuse(): void
    {
        $this->report('2025');
        $this->report('2026');
        $this->storeSettings(['fiscal_year_start_month' => 9]);

        $this->assertProposed('2027-09-01', '2028-08-31', '2027-2028');
    }

    /**
     * A new site: an empty report of last year is of no use to anybody
     */
    public function test_a_year_with_nothing_in_the_website_gives_way_to_the_one_under_way(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('2027', at: '2027-01-05 18:00')]);

        $this->assertProposed('2027-01-01', '2027-12-31');
    }

    /**
     * The one that is over is free, but of no use, so the one offered has not started yet
     */
    public function test_when_it_had_nothing_and_the_one_under_way_has_its_report_it_is_the_next_one(): void
    {
        $this->web->read('game-tables.table', 'Partidas', []);
        $this->report('2027');

        $this->assertProposed('2028-01-01', '2028-12-31');
    }

    public function test_a_year_that_could_not_be_read_is_offered_all_the_same(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [])->failed('core.event', 'Eventos');
        $this->assertProposed('2026-01-01', '2026-12-31');
    }

    /**
     * It is asked only when it decides something
     */
    public function test_the_website_is_not_asked_about_a_year_that_has_its_report(): void
    {
        $this->report('2026');
        $this->service()->proposedPeriod();

        $this->assertSame([], $this->web->asked);
    }

    /**
     * It is only an offer, seen before saving; creating the report is what is refused
     */
    public function test_with_settings_that_cannot_be_read_the_year_starts_in_january(): void
    {
        $this->storeRawSettings('{"fiscal_year_start_month": 13}');

        $this->assertProposed('2026-01-01', '2026-12-31');
    }

    private function assertProposed(string $startsOn, string $endsOn, ?string $name = null, ?string $withActivityAt = null): void
    {
        if ($withActivityAt !== null) {
            $this->web->read('core.event', 'Eventos', [$this->webEvent('019b0000-0000-7000-8000-0000000000e9', at: $withActivityAt)]);
        }

        $period = $this->service()->proposedPeriod();
        $this->assertSame([$startsOn, $endsOn], [$period->startsOn->format('Y-m-d'), $period->endsOn->format('Y-m-d')]);
        $this->assertNull($this->service()->overlapping(ReportPeriod::fromDays($startsOn, $endsOn)));

        if ($name !== null) {
            $this->assertSame($name, $period->suggestedFiscalYear());
        }
    }

    private function service(): ActivityReportServiceInterface
    {
        return $this->app->make(ActivityReportServiceInterface::class);
    }
}
