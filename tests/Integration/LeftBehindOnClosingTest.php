<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use App\Application\PeriodActivities\DTOs\ActivityAttendanceDTO;
use App\Application\PeriodActivities\DTOs\ActivityCampaignDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Domain\PeriodActivities\PeriodActivityKind;
use Illuminate\Support\Facades\DB;
use Modules\ActivityReport\Application\DTOs\ActivityByHandDTO;
use Modules\ActivityReport\Application\DTOs\ActivityReviewDTO;
use Modules\ActivityReport\Application\Services\ActivityReviewServiceInterface;
use Modules\ActivityReport\Application\Services\EditionContentsServiceInterface;
use Modules\ActivityReport\Application\Services\ReportClosingServiceInterface;
use Modules\ActivityReport\Domain\Closing\ClosingBlocker;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Exceptions\ReportChangedException;
use Modules\ActivityReport\Domain\Exceptions\ReportNotReadyException;
use Modules\ActivityReport\Domain\Review\CorrectedField;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\AssertsRefusals;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use Tests\Support\Modules\ModuleTestCase;

/**
 * What the web no longer gives: its place goes when the report is generated again, and the rest when it is
 * closed, unless the board keeps it. Nothing the report tells changes.
 */
final class LeftBehindOnClosingTest extends ModuleTestCase
{
    use AssertsRefusals;
    use CreatesActivityReports;
    use GeneratesReports;

    private const string EVENT = '019b0000-0000-7000-8000-0000000000e1';

    private const string HIDDEN_EVENT = '019b0000-0000-7000-8000-0000000000e2';

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo($this->at('2027-01-20 10:00'));
        $this->fakeWeb();
    }

    public function test_generating_again_erases_the_place_and_the_copy_next_to_the_correction(): void
    {
        $this->games([$this->webGame('gone', 'Partida de Ana', [$this->account()], directors: [$this->account()], place: 'Casa de Ana'), $this->webGame('kept', 'La que se queda', [$this->account()], place: 'Casa de Eva')]);
        $report = $this->generate($this->report('2026'));
        $this->correct($report, 'gone', new Corrections(place: 'Un local', volunteers: 2));
        $this->correct($report, 'kept', new Corrections(place: 'Otro local'));
        $this->games([]);
        // Marked and wanted before the place would go
        DB::table('activity_report_reviews')->where('activity_id', $this->stored($report, 'kept')->id)->update(['is_kept' => true]);
        $changedAt = DB::table('activity_report_reviews')->pluck('updated_at', 'activity_id')->all();

        $this->travel(1)->hours();
        $report = $this->generate($report);

        [$gone, $kept] = [$this->stored($report, 'gone'), $this->stored($report, 'kept')];
        $this->assertSame([null, 'Partida de Ana', 'Un local', 2], [$gone->place, $gone->title, $gone->review?->place, $gone->review?->volunteers]);
        $this->assertSame(['volunteers' => 1], $gone->review?->seen);
        $this->assertSame(['Casa de Eva', 'Otro local', ['place' => 'Casa de Eva']], [$kept->place, $kept->review?->place, $kept->review?->seen]);
        // The board wrote nothing now
        $this->assertEquals($changedAt, DB::table('activity_report_reviews')->pluck('updated_at', 'activity_id')->all());

        // Kept afterwards it counts without its place, which the board can write
        $this->keep($report, 'gone');
        $this->correct($report, 'gone', new Corrections);
        $this->assertNull($this->activity($report, 'gone')->facts->place);
        $this->correct($report, 'gone', new Corrections(place: 'El local de siempre'));
        $this->assertSame([true, 'El local de siempre'], [$this->activity($report, 'gone')->counts, $this->activity($report, 'gone')->facts->place]);
        $this->assertSame('El local de siempre', $this->activity($this->generate($report), 'gone')->facts->place);
    }

    /**
     * Drafts of a version that kept everything: there is no migration
     */
    public function test_what_an_earlier_version_left_goes_when_its_source_answers(): void
    {
        $this->games([$this->webGame('g', 'Partida', [$this->account()], place: 'Casa de Ana')]);
        $report = $this->generate($this->report('2026'));
        $this->games([]);
        $report = $this->generate($report);
        $this->stored($report, 'g')->forceFill(['place' => 'Casa de Ana'])->save();

        $this->web->failed('game-tables.table', 'Partidas');
        $report = $this->generate($report);
        $this->assertSame('Casa de Ana', $this->stored($report, 'g')->place);

        $this->games([]);
        $this->assertNull($this->stored($this->generate($report), 'g')->place);
    }

    public function test_closing_deletes_what_is_gone_and_everything_said_of_it(): void
    {
        $report = $this->reportWithEverything();
        $ids = $report->activities()->pluck('id', 'source_id')->all();
        $this->assertCount(4, $this->closing()->prospect($report->id)->going());

        $this->close($report);

        $this->assertEqualsCanonicalizing(
            [self::EVENT, 'stays', 'kept', 'unread', 'of-hidden', 'only-members', 'session', 'becomes'],
            $report->activities()->whereNot('source', 'manual')->pluck('source_id')->all(),
        );
        $this->assertSame(1, $report->activities()->where('source', 'manual')->count());
        $this->assertDatabaseMissing('activity_report_reviews', ['activity_id' => $ids['gone']]);
        $this->assertDatabaseMissing('activity_report_reviews', ['activity_id' => $ids[self::HIDDEN_EVENT]]);
        $this->assertDatabaseHas('activity_report_reviews', ['activity_id' => $ids['kept'], 'is_kept' => true]);
        foreach (['Se fue', 'Lo de la junta', 'Jornadas ocultas'] as $text) {
            $this->assertStringNotContainsString($text, $this->everything());
        }
    }

    /**
     * It was hidden and corrected, and is on the website again: nobody could tell, since its source failed
     */
    public function test_what_could_not_be_read_the_last_time_is_not_deleted(): void
    {
        $game = $this->webGame('g', 'Partida', [$this->account()], place: 'Local');
        $this->games([$game]);
        $report = $this->generate($this->report('2026'));
        $this->correct($report, 'g', new Corrections('Lo de la junta'));
        $this->hide($report, 'g');
        $this->games([]);
        $report = $this->generate($report);
        $this->assertCount(1, $this->closing()->prospect($report->id)->going());

        $this->web->failed('game-tables.table', 'Partidas');
        $report = $this->generate($report);
        $this->assertSame([], $this->closing()->prospect($report->id)->going());
        $before = $this->editions($report);
        $this->close($report);
        $this->assertSame([ActivityState::Gone, 'Lo de la junta', true], [$this->stored($report, 'g')->state, $this->stored($report, 'g')->review?->title, $this->stored($report, 'g')->review?->is_hidden]);
        $this->assertSame($before, $this->editions($report));

        // Reopened and read, it is still as the board left it
        $this->closing()->reopen($report->id);
        $this->games([$game]);
        $this->assertSame([ActivityState::Current, true], [$this->stored($this->generate($report), 'g')->state, $this->activity($report, 'g')->isHidden]);
    }

    /**
     * It changed on the website after the board corrected it, so the old text is nowhere but here
     */
    public function test_closing_erases_what_the_web_said_when_it_was_corrected(): void
    {
        $this->games([$this->webGame('g', 'En casa de Ana', [$this->account()], directors: [$this->account()], place: 'Calle Mayor 3'), $this->webGame('other')]);
        $report = $this->generate($this->report('2026'));
        $this->correct($report, 'g', new Corrections('Una partida', 'Un local', volunteers: 2));
        $this->correct($report, 'other', new Corrections(volunteers: 1));
        $this->games([$this->webGame('g', 'Partida', [$this->account()], directors: [$this->account()], place: 'Local'), $this->webGame('other')]);
        $this->travel(1)->hours();
        $report = $this->generate($report);
        $review = $this->activity($report, 'g')->review;
        $this->assertSame([CorrectedField::Title, CorrectedField::Place], $review->changedOnTheWeb($this->activity($report, 'g')->web));
        $rows = static fn (): array => DB::table('activity_report_reviews')->orderBy('activity_id')->get(['activity_id', 'title', 'place', 'volunteers', 'revision', 'updated_at'])->toArray();
        $before = [$rows(), $this->editions($report)];
        $this->travel(1)->hours();

        $this->close($report);

        foreach (['En casa de Ana', 'Calle Mayor 3'] as $text) {
            $this->assertStringNotContainsString($text, $this->everything());
        }
        $this->assertSame([['volunteers' => 1], ['volunteers' => null]], [$this->stored($report, 'g')->review?->seen, $this->stored($report, 'other')->review?->seen]);
        $this->assertEquals($before, [$rows(), $this->editions($report)]);

        $this->closing()->reopen($report->id);
        $this->assertSame([], $this->activity($report, 'g')->review->changedOnTheWeb($this->activity($report, 'g')->web));
    }

    /**
     * The paper and the sheet are drawn from this and nothing else
     */
    public function test_both_editions_say_the_same_before_and_after(): void
    {
        $report = $this->reportWithEverything();
        $before = $this->editions($report);
        $this->assertStringContainsString('La que se mantiene', $before);
        $this->assertStringNotContainsString('De las ocultas', $before);

        $this->close($report);
        $this->assertSame($before, $this->editions($report));

        $this->closing()->reopen($report->id);
        $this->assertSame($before, $this->editions($report));
        $this->assertFalse($this->review()->report($report->id)->totals(Edition::External)->outdated);

        $this->assertSame($before, $this->editions($this->generate($report)));
        $this->close($report);
        $this->assertSame($before, $this->editions($report));
    }

    /**
     * Deleted for good: it comes back as any new one, with nothing the board said
     */
    public function test_one_that_comes_back_after_reopening_is_a_new_one(): void
    {
        $this->games([$this->webGame('g', 'Partida', [$this->account()], place: 'Local')]);
        $report = $this->generate($this->report('2026'));
        $this->correct($report, 'g', new Corrections('Lo de la junta'));
        $id = $this->stored($report, 'g')->id;
        $this->games([]);
        $report = $this->generate($report);
        $this->close($report);
        $this->closing()->reopen($report->id);
        $this->assertSame(0, $report->activities()->count());

        $this->games([$this->webGame('g', 'Partida', [$this->account()], place: 'Local')]);
        $report = $this->generate($report);

        $back = $this->stored($report, 'g');
        $this->assertNotSame($id, $back->id);
        $this->assertSame(['Partida', 'Local', null], [$back->title, $back->place, $back->review]);
        $this->assertSame(1, $this->review()->report($report->id)->totals(Edition::External)->activities);
    }

    public function test_a_refused_closing_deletes_nothing(): void
    {
        $report = $this->reportWithEverything();
        $before = $this->everything();
        $this->assertRefused(ReportChangedException::class, fn () => $this->closing()->close($report->id, 'another'));
        $this->assertSame($before, $this->everything());

        // Wanted while the dialog was open
        $seen = $this->closing()->prospect($report->id)->version;
        $this->keep($report, 'gone');
        $before = $this->everything();
        $this->assertRefused(ReportChangedException::class, fn () => $this->closing()->close($report->id, $seen));
        $this->assertRefused(ReportNotReadyException::class, fn () => $this->close($report));
        $this->assertSame($before, $this->everything());
    }

    /**
     * Nobody knows how many played it, so no figure asks for it: whatever it was part of still tells it
     */
    public function test_one_let_go_since_it_was_generated_needs_another_generation(): void
    {
        $session = new PeriodActivityDTO('s', PeriodActivityKind::CampaignSession, 'Sesión uno', $this->at('2026-04-10 18:00'), null, ActivityAttendanceDTO::unknown(), null, campaign: new ActivityCampaignDTO('c1', 'La campaña de Ana'));
        $this->web->read('game-tables.campaign_session', 'Sesiones', [$session, $this->webSession('other', 'Otra', [], new ActivityCampaignDTO('c2', 'La Marca del Este'))]);
        $report = $this->generate($this->report('2026'));
        $this->web->read('game-tables.campaign_session', 'Sesiones', [$this->webSession('other', 'Otra', [], new ActivityCampaignDTO('c2', 'La Marca del Este'))]);
        $report = $this->generate($report);
        $this->keep($report, 's');
        $report = $this->generate($report);
        $this->keep($report, 's', false);
        $this->assertDatabaseHas('activity_report_campaigns', ['title' => 'La campaña de Ana']);
        $this->assertFalse($this->review()->report($report->id)->totals(Edition::Members)->outdated);
        $this->assertSame(ClosingBlocker::Outdated, $this->closing()->prospect($report->id)->blocker);
        $this->assertRefused(ReportNotReadyException::class, fn () => $this->close($report));

        $report = $this->generate($report);
        $before = $this->editions($report);
        $this->close($report);

        $this->assertStringNotContainsString('La campaña de Ana', $this->everything());
        $this->assertStringContainsString('La Marca del Este', $this->everything());
        $this->assertSame($before, $this->editions($report));
    }

    /**
     * One of each: what goes (a corrected game, a hidden event, one hidden and one that is a session now) and
     * what stays (read, kept, not read, of a gone event, only for members and by hand)
     */
    private function reportWithEverything(): ActivityReportModel
    {
        [$ana, $eva] = [$this->account(), $this->account()];
        $events = [$this->webEvent(self::EVENT, accounts: [$ana, $eva]), $this->webEvent(self::HIDDEN_EVENT, 'Jornadas ocultas', [$ana])];
        $stays = $this->webGame('stays', 'La de siempre', [$ana], directors: [$eva], eventId: self::EVENT, place: 'Local');
        $ofHidden = [$this->webGame('of-hidden', 'De las ocultas', [$ana, $eva], eventId: self::HIDDEN_EVENT)];
        $sessions = [$this->webSession('session', 'Sesión uno', [$ana], new ActivityCampaignDTO('c1', 'La Marca del Este'))];
        $this->web->read('core.event', 'Eventos', $events)
            ->read('game-tables.campaign_session', 'Sesiones', $sessions)
            ->read('tournaments.tournament', 'Torneos', [$this->webGame('unread', 'Copa', [$eva], place: 'Pabellón')]);
        $this->games([
            $stays,
            ...$ofHidden,
            $this->webGame('only-members', 'Para socios', [$eva]),
            $this->webGame('gone', 'Se fue', [$ana, $eva], directors: [$ana], place: 'Casa de Ana'),
            $this->webGame('hidden', 'Se fue oculta', [$ana]),
            $this->webGame('kept', 'La que se mantiene', [$eva], directors: [$eva], eventId: self::EVENT, place: 'Casa de Eva'),
            $this->webGame('becomes', 'Será sesión', [$ana]),
        ]);
        $report = $this->generate($this->report('2026'));
        $this->correct($report, 'gone', new Corrections('Lo de la junta', 'Un local', 'Lo que se hizo'));
        $this->correct($report, 'only-members', new Corrections, inExternal: false);
        $this->hide($report, self::HIDDEN_EVENT);
        $this->hide($report, 'hidden');
        $this->review()->addByHand($report->id, new ActivityByHandDTO(PeriodActivityKind::Event, $this->at('2026-05-20 18:00'), null, new ActivityReviewDTO(new Corrections('Mesa redonda', 'Biblioteca'))));

        $this->web->read('core.event', 'Eventos', [$events[0]])
            ->read('game-tables.campaign_session', 'Sesiones', [...$sessions, $this->webSession('becomes', 'Ya es sesión', [$ana], new ActivityCampaignDTO('c1', 'La Marca del Este'))])
            ->failed('tournaments.tournament', 'Torneos');
        $this->games([$stays, ...$ofHidden, $this->webGame('only-members', 'Para socios', [$eva])]);
        $report = $this->generate($report);
        $this->keep($report, 'kept');

        return $this->generate($report);
    }

    /**
     * All both editions say, but whether it is final
     */
    private function editions(ActivityReportModel $report): string
    {
        return implode("\n", array_map(function (Edition $edition) use ($report): string {
            $said = print_r($this->app->make(EditionContentsServiceInterface::class)->of($report->id, $edition), true);

            return (string) preg_replace('/\[isFinal\] => 1?/', '', $said);
        }, Edition::cases()));
    }

    private function everything(): string
    {
        return implode("\n", array_map(static fn (string $table): string => json_encode(DB::table($table)->get(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), [
            'activity_report_reports', 'activity_report_activities', 'activity_report_reviews', 'activity_report_drafts', 'activity_report_campaigns', 'activity_report_texts',
        ]));
    }

    /**
     * @param  list<PeriodActivityDTO>  $games
     */
    private function games(array $games): void
    {
        $this->web->read('game-tables.table', 'Partidas', $games);
    }

    private function correct(ActivityReportModel $report, string $sourceId, Corrections $corrections, bool $inExternal = true): void
    {
        $id = $this->stored($report, $sourceId)->id;
        $this->review()->correct($report->id, $id, $this->versionOf($report, $id), new ActivityReviewDTO($corrections, $inExternal));
    }

    private function hide(ActivityReportModel $report, string $sourceId): void
    {
        $id = $this->stored($report, $sourceId)->id;
        $this->review()->hide($report->id, $id, $this->versionOf($report, $id));
    }

    private function keep(ActivityReportModel $report, string $sourceId, bool $kept = true): void
    {
        $id = $this->stored($report, $sourceId)->id;
        $this->review()->keep($report->id, $id, $this->versionOf($report, $id), $kept);
    }

    private function versionOf(ActivityReportModel $report, string $id): string
    {
        return (string) $this->review()->report($report->id)->version($id);
    }

    private function activity(ActivityReportModel $report, string $sourceId): ReviewedActivity
    {
        $activity = $this->review()->report($report->id)->activity($this->stored($report, $sourceId)->id);
        $this->assertInstanceOf(ReviewedActivity::class, $activity);

        return $activity;
    }

    private function close(ActivityReportModel $report): void
    {
        $this->closing()->close($report->id, $this->closing()->prospect($report->id)->version);
    }

    private function closing(): ReportClosingServiceInterface
    {
        return $this->app->make(ReportClosingServiceInterface::class);
    }

    private function review(): ActivityReviewServiceInterface
    {
        return $this->app->make(ActivityReviewServiceInterface::class);
    }
}
