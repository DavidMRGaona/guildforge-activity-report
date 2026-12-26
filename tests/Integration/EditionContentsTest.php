<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\ActivityReport\Application\Services\EditionContentsServiceInterface;
use Modules\ActivityReport\Application\Services\ReportTextsServiceInterface;
use Modules\ActivityReport\Domain\Closing\ClosingBlocker;
use Modules\ActivityReport\Domain\Editions\EditionContents;
use Modules\ActivityReport\Domain\Editions\EditionNote;
use Modules\ActivityReport\Domain\Editions\PublishedActivity;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\ReportNotReadyException;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use Tests\Support\Modules\ModuleTestCase;

/**
 * An edition as it is read from what is stored
 */
final class EditionContentsTest extends ModuleTestCase
{
    use CreatesActivityReports;
    use GeneratesReports;

    private const string EVENT = '01990000-0000-7000-8000-000000000001';

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeWeb();
        $this->travelTo($this->at('2027-01-10 12:00'));
    }

    public function test_it_says_what_is_stored(): void
    {
        $account = $this->account();
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$account], guests: 2)]);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$account], eventId: self::EVENT), $this->webGame('loose', players: [$account])]);
        $report = $this->generate($this->report('2026'));
        $this->app->make(ReportTextsServiceInterface::class)->save($report->id, 0, new BoardTexts('Hola'));

        $contents = $this->contents($report->id);

        $this->assertSame(['2026', '2026-12-31', false, null, 'Hola'], [$contents->year, $contents->period->endsOn->format('Y-m-d'), $contents->isFinal, $contents->until, $contents->introduction]);
        $this->assertSame([3, 'Jornadas'], [$contents->events[0]->attendees, $contents->events[0]->title]);
        $this->assertSame(['game_session' => 1], $contents->events[0]->included);
        $this->assertSame([2, 4], [$contents->totals->activities, $contents->totals->attendances]);
        $this->assertSame(1, $contents->games->sum->activities);
        $this->assertCount(3, $contents->activities());
        $this->assertContains(EditionNote::Registrations, $contents->notes());
    }

    /**
     * The end of the period is midnight where people see it, not in the storage zone
     */
    public function test_it_goes_until_it_was_generated_when_the_period_was_not_over(): void
    {
        $this->travelTo($this->at('2026-12-31 23:59'));
        $early = $this->generate($this->report('2026'));
        $this->assertEquals($this->at('2026-12-31 23:59'), $this->contents($early->id)->until);

        $this->travelTo($this->at('2027-01-01 00:00'));
        $this->assertNull($this->contents($this->generate($early)->id)->until);
    }

    /**
     * What it says would be of other days than the ones the report is said to be of
     */
    public function test_with_another_period_since_it_was_generated_there_is_no_edition(): void
    {
        $report = $this->generate($this->report('2026'));
        $report->forceFill(['fiscal_year' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31'])->save();

        $this->assertNoEdition($report->id, ClosingBlocker::PeriodChanged);
    }

    public function test_only_another_name_for_the_year_is_what_the_board_says(): void
    {
        $report = $this->generate($this->report('2026'));
        $report->forceFill(['fiscal_year' => 'Curso 2026'])->save();

        $this->assertSame('Curso 2026', $this->contents($report->id)->year);
    }

    public function test_a_closed_report_is_final(): void
    {
        $report = $this->generate($this->report('2026'));
        $report->forceFill(['status' => ReportStatus::Closed])->save();

        $this->assertTrue($this->contents($report->id)->isFinal);
    }

    public function test_a_report_that_was_never_generated_has_no_edition(): void
    {
        $this->assertNoEdition($this->report('2026')->id, ClosingBlocker::NeverGenerated);
    }

    public function test_an_unknown_report_is_not_found(): void
    {
        $this->expectException(ActivityReportNotFoundException::class);

        $this->contents(Str::uuid7()->toString());
    }

    public function test_the_queries_do_not_grow_with_the_activities(): void
    {
        $queries = function (int $games): int {
            $year = 2026 - $games;
            $this->web->read('game-tables.table', 'Partidas', array_map(fn (int $game): object => $this->webGame("g{$game}", at: "{$year}-03-14 11:00"), range(1, $games)));
            $report = $this->generate($this->report((string) $year));
            $this->assertSame($games, $this->contents($report->id)->totals->activities);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->contents($report->id);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->assertSame($queries(1), $queries(12));
    }

    public function test_the_activities_within_an_event_say_it(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$this->account()])]);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', eventId: self::EVENT)]);
        $activities = $this->contents($this->generate($this->report('2026'))->id, Edition::Members)->activities();

        $this->assertSame([['Jornadas', false, null], ['Partida', true, 'Jornadas']], array_map(static fn (PublishedActivity $activity): array => [$activity->title, $activity->isWithin, $activity->event], $activities));
    }

    private function assertNoEdition(string $reportId, ClosingBlocker $because): void
    {
        try {
            $this->contents($reportId);
            $this->fail('It said something');
        } catch (ReportNotReadyException $refused) {
            $this->assertSame($because, $refused->blocker);
        }
    }

    private function contents(string $reportId, Edition $edition = Edition::External): EditionContents
    {
        return $this->app->make(EditionContentsServiceInterface::class)->of($reportId, $edition);
    }
}
