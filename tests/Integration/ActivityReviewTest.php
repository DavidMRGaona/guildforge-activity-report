<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use App\Application\PeriodActivities\DTOs\ActivityCampaignDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\ActivityReport\Application\DTOs\ActivityByHandDTO;
use Modules\ActivityReport\Application\DTOs\ActivityReviewDTO;
use Modules\ActivityReport\Application\Services\ActivityReviewServiceInterface;
use Modules\ActivityReport\Application\Services\ReportGenerationServiceInterface;
use Modules\ActivityReport\Domain\Draft\ActivityKey;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\ActivityChangedException;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\InvalidCorrectionException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Review\AttendanceCorrection;
use Modules\ActivityReport\Domain\Review\CorrectedField;
use Modules\ActivityReport\Domain\Review\CorrectionProblem;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\EditionTotals;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Infrastructure\Jobs\GenerateReportJob;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportReviewModel;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\PeriodActivities\FakePeriodActivities;
use Throwable;

/**
 * What the board says of the activities, stored, and what a generation does with it: read it and leave it
 */
final class ActivityReviewTest extends ModuleTestCase
{
    use CreatesActivityReports;
    use GeneratesReports;

    private const string EVENT = '019b0000-0000-7000-8000-0000000000e1';

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo($this->at('2026-06-15 10:00'));
        $this->fakeWeb();
    }

    public function test_a_correction_goes_over_the_web_and_generating_again_does_not_touch_it(): void
    {
        $report = $this->reportWithTwoGames();
        $game = $this->stored($report, 'g1');
        $this->correct($report, 'g1', new Corrections('Otra', 'Biblioteca', 'Con merienda', AttendanceCorrection::of(6, 3, 2, 1), 4, PeriodActivityAccess::Open, 0, 550));
        $review = $this->rowsOf('activity_report_reviews');

        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g1', 'Nueva en la web', [$this->account()]), $this->webGame('g2', 'Dos')]);
        $this->travel(1)->hours();
        $report = $this->generate($report);

        $this->assertSame($review, $this->rowsOf('activity_report_reviews'));
        $this->assertSame(['Nueva en la web', 1, $game->id], [$this->stored($report, 'g1')->title, $this->stored($report, 'g1')->attendees, $this->stored($report, 'g1')->id]);
        $activity = $this->activity($report, 'g1');
        $this->assertSame(['Otra', 'Biblioteca', PeriodActivityAccess::Open, 0, 550], [$activity->facts->title, $activity->facts->place, $activity->facts->access, $activity->facts->memberCents, $activity->facts->nonMemberCents]);
        $this->assertSame([6, 3, 2, 1, 4, 'Con merienda'], [$activity->attendance->total, $activity->attendance->members, $activity->attendance->nonMembers, $activity->attendance->noData, $activity->volunteers->count, $activity->review->corrections->description]);
        $this->assertSame([CorrectedField::Title, CorrectedField::Attendance, CorrectedField::Volunteers], $activity->review->changedOnTheWeb($activity->web));
        $this->assertSame([2, 6], [$this->totalsOf($report)->activities, $this->totalsOf($report)->attendances]);
    }

    public function test_what_is_no_longer_written_goes_back_to_the_web_and_a_zero_does_not(): void
    {
        $report = $this->reportWithTwoGames();
        $this->correct($report, 'g1', new Corrections('Otra', attendance: AttendanceCorrection::of(0), volunteers: 0));
        $this->assertSame([0, 0], [$this->activity($report, 'g1')->attendance->total, $this->activity($report, 'g1')->volunteers->count]);

        $this->correct($report, 'g1', new Corrections(attendance: AttendanceCorrection::of(0)));
        $this->assertSame(['Uno', 0, 1], [$this->activity($report, 'g1')->facts->title, $this->activity($report, 'g1')->attendance->total, $this->activity($report, 'g1')->volunteers->count]);

        $this->correct($report, 'g1', new Corrections);
        $this->assertSame(2, $this->activity($report, 'g1')->attendance->total);
        $this->assertFalse($this->totalsOf($report)->outdated);
    }

    public function test_hidden_and_editions_stay_after_generating_and_the_people_follow_them(): void
    {
        $report = $this->reportWithTwoGames();
        $this->correct($report, 'g1', new Corrections, inExternal: false);
        $this->hide($report, 'g2');
        $this->assertSame([0, true], [$this->totalsOf($report)->activities, $this->totalsOf($report)->outdated]);

        $report = $this->generate($report);
        $this->assertSame([[0, false], [1, 2, false]], [
            [$this->totalsOf($report)->activities, $this->totalsOf($report)->outdated],
            [$this->totalsOf($report, Edition::Members)->activities, $this->totalsOf($report, Edition::Members)->people, $this->totalsOf($report, Edition::Members)->outdated],
        ]);

        // Shown again, one goes back only to the edition it was in
        $this->hide($report, 'g1');
        $this->hide($report, 'g1', false);
        $this->assertSame([Edition::Members], $this->activity($report, 'g1')->editions);
    }

    public function test_one_added_by_hand_is_never_touched_by_a_generation(): void
    {
        $report = $this->reportWithTwoGames();
        $id = $this->service()->addByHand($report->id, $this->byHand('Mesa redonda', '2026-03-20 18:00', new Corrections('Mesa redonda', 'Biblioteca', 'Sobre juegos', AttendanceCorrection::of(20), 2, PeriodActivityAccess::Open, 0, 0)));
        $columns = static fn (): array => array_diff_key((array) DB::table('activity_report_activities')->where('id', $id)->first(), ['counted' => 1, 'was_counted' => 1]);
        $before = $columns();

        $this->web->read('game-tables.table', 'Partidas', []);
        $this->travel(1)->hours();
        $report = $this->generate($report);

        $this->assertSame($before, $columns());
        $activity = $this->service()->report($report->id)->activity($id);
        $this->assertInstanceOf(ReviewedActivity::class, $activity);
        $this->assertSame([ActivityState::Current, 'Sobre juegos', 20, 20], [$activity->web->state, $activity->review->corrections->description, $activity->attendance->total, $activity->attendance->noData]);
        $this->assertSame([1, 20, 20, 2, false], [$this->totalsOf($report)->activities, $this->totalsOf($report)->attendances, $this->totalsOf($report)->people, $this->totalsOf($report)->volunteers, $this->totalsOf($report)->outdated]);

        $report->forceFill(['ends_on' => '2026-02-28'])->save();
        $report = $this->generate($report);
        $this->assertSame([ActivityState::OutOfPeriod, 0], [ActivityReportActivityModel::query()->findOrFail($id)->state, $this->totalsOf($report)->activities]);
    }

    public function test_one_added_by_hand_is_changed_and_deleted_for_good(): void
    {
        $report = $this->reportWithTwoGames();
        $id = $this->service()->addByHand($report->id, $this->byHand('Mesa redonda'));
        $this->assertNull($this->service()->report($report->id)->activity($id)?->attendance->total);

        $this->service()->changeByHand($report->id, $id, $this->versionOf($report, $id), new ActivityByHandDTO(PeriodActivityKind::Tournament, $this->at('2026-04-01 10:00'), $this->at('2026-04-01 20:00'), new ActivityReviewDTO(new Corrections('Copa', attendance: AttendanceCorrection::of(8, 8, 0, 0)), inExternal: false)));
        $activity = $this->service()->report($report->id)->activity($id);
        $this->assertInstanceOf(ReviewedActivity::class, $activity);
        $this->assertSame(['Copa', PeriodActivityKind::Tournament, 8, [Edition::Members]], [$activity->facts->title, $activity->facts->kind, $activity->attendance->members, $activity->editions]);

        $this->service()->deleteByHand($report->id, $id, $this->versionOf($report, $id));
        $this->assertNull($this->service()->report($report->id)->activity($id));
        $this->assertSame([2, 0], [ActivityReportActivityModel::query()->count(), ActivityReportReviewModel::query()->count()]);
    }

    public function test_one_of_the_web_is_not_deleted_nor_changed_as_if_it_were_by_hand(): void
    {
        $report = $this->reportWithTwoGames();
        $id = $this->stored($report, 'g1')->id;
        $byHand = $this->service()->addByHand($report->id, $this->byHand('Mesa redonda'));

        foreach ([
            fn () => $this->service()->deleteByHand($report->id, $id, $this->versionOf($report, $id)),
            fn () => $this->service()->changeByHand($report->id, $id, $this->versionOf($report, $id), $this->byHand('Mía')),
            fn () => $this->service()->correct($report->id, $byHand, $this->versionOf($report, $byHand), new ActivityReviewDTO(new Corrections('Mía'))),
            fn () => $this->service()->keep($report->id, $id, $this->versionOf($report, $id)),
        ] as $write) {
            $this->assertRefused(ActivityChangedException::class, $write);
        }
        $this->assertSame('Uno', $this->stored($report, 'g1')->title);
    }

    /**
     * @return array<string, array{string, CorrectionProblem}>
     */
    public static function daysThatDoNotFit(): array
    {
        return [
            'the day before' => ['2025-12-31 23:59', CorrectionProblem::OutOfPeriod],
            'the day after' => ['2027-01-01 00:00', CorrectionProblem::OutOfPeriod],
            'later today' => ['2026-06-15 10:01', CorrectionProblem::StillToCome],
        ];
    }

    #[DataProvider('daysThatDoNotFit')]
    public function test_one_by_hand_starts_in_the_period_and_not_later_than_now(string $at, CorrectionProblem $problem): void
    {
        $report = $this->reportWithTwoGames();
        $this->service()->addByHand($report->id, $this->byHand('El primer minuto', '2026-01-01 00:00'));

        try {
            $this->service()->addByHand($report->id, $this->byHand('Mesa redonda', $at));
            $this->fail('It was added');
        } catch (InvalidCorrectionException $refused) {
            $this->assertSame($problem, $refused->problem);
        }
        $this->assertSame(3, $report->activities()->count());
    }

    public function test_the_second_of_two_people_does_not_write_over_the_first(): void
    {
        $report = $this->reportWithTwoGames();
        $id = $this->stored($report, 'g1')->id;
        $byHand = $this->service()->addByHand($report->id, $this->byHand('Mesa redonda'));
        [$seen, $seenByHand] = [$this->versionOf($report, $id), $this->versionOf($report, $byHand)];
        $this->service()->correct($report->id, $id, $seen, new ActivityReviewDTO(new Corrections('De la primera')));
        $this->service()->changeByHand($report->id, $byHand, $seenByHand, $this->byHand('De la primera'));

        foreach ([
            fn () => $this->service()->correct($report->id, $id, $seen, new ActivityReviewDTO(new Corrections('De la segunda'))),
            fn () => $this->service()->hide($report->id, $id, $seen),
            fn () => $this->service()->changeByHand($report->id, $byHand, $seenByHand, $this->byHand('De la segunda')),
            fn () => $this->service()->deleteByHand($report->id, $byHand, $seenByHand),
        ] as $write) {
            $this->assertRefused(ActivityChangedException::class, $write);
        }
        $this->assertSame(['De la primera', 'De la primera'], [$this->activity($report, 'g1')->facts->title, $this->activity($report, $byHand)->facts->title]);
    }

    public function test_what_was_open_before_generating_again_is_not_saved_after(): void
    {
        $report = $this->reportWithTwoGames();
        $id = $this->stored($report, 'g1')->id;
        $seen = $this->versionOf($report, $id);
        $this->travel(1)->minutes();
        $report = $this->generate($report);

        $this->assertRefused(ActivityChangedException::class, fn () => $this->service()->correct($report->id, $id, $seen, new ActivityReviewDTO(new Corrections('Tarde'))));
    }

    public function test_nothing_is_written_while_it_is_generated_nor_once_closed(): void
    {
        $report = $this->reportWithTwoGames();
        $byHand = $this->service()->addByHand($report->id, $this->byHand('Mesa redonda'));
        $id = $this->stored($report, 'g1')->id;
        $version = $this->versionOf($report, $id);
        $before = [$this->rowsOf('activity_report_activities'), $this->rowsOf('activity_report_reviews')];

        foreach ([ReportStatus::Generating, ReportStatus::Closed] as $status) {
            $report->forceFill(['status' => $status])->save();

            foreach ([
                fn () => $this->service()->correct($report->id, $id, $version, new ActivityReviewDTO(new Corrections('Otra'))),
                fn () => $this->service()->hide($report->id, $id, $version),
                fn () => $this->service()->keep($report->id, $id, $version),
                fn () => $this->service()->addByHand($report->id, $this->byHand('Otra')),
                fn () => $this->service()->changeByHand($report->id, $byHand, $version, $this->byHand('Otra')),
                fn () => $this->service()->deleteByHand($report->id, $byHand, $version),
            ] as $write) {
                $this->assertRefused(ReportLockedException::class, $write);
            }
        }
        $this->assertSame($before, [$this->rowsOf('activity_report_activities'), $this->rowsOf('activity_report_reviews')]);
    }

    /**
     * The generation gives up, the board corrects, and the late job ends then
     */
    public function test_a_late_job_does_not_write_over_what_was_corrected_since(): void
    {
        $report = $this->reportWithTwoGames();
        Queue::fake();
        $this->app->make(ReportGenerationServiceInterface::class)->request($report->id);
        $job = Queue::pushed(GenerateReportJob::class)->sole();
        $this->assertInstanceOf(GenerateReportJob::class, $job);
        $this->travel(3)->hours();
        $this->app->make(ReportGenerationServiceInterface::class)->releaseAbandoned();
        $this->correct($report, 'g1', new Corrections('Corregida'));
        $before = [$this->rowsOf('activity_report_activities'), $this->rowsOf('activity_report_reviews')];

        $job->handle($this->app->make(ReportGenerationServiceInterface::class));

        $this->assertSame($before, [$this->rowsOf('activity_report_activities'), $this->rowsOf('activity_report_reviews')]);
    }

    public function test_an_activity_that_went_away_is_kept_within_its_event_and_let_go(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$this->account(), $this->account()])]);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$this->account()], eventId: self::EVENT), $this->webGame('loose', players: [$this->account()])]);
        $report = $this->generate($this->report('2026'));
        $this->web->read('game-tables.table', 'Partidas', []);
        $report = $this->generate($report);
        $this->assertSame([1, 2], [$this->totalsOf($report)->activities, $this->totalsOf($report)->attendances]);

        $this->keep($report, 'g');
        $this->keep($report, 'loose');
        $this->assertSame($this->stored($report, self::EVENT)->id, $this->stored($report, 'g')->parent_id);
        $this->assertSame([2, 3], [$this->totalsOf($report)->activities, $this->totalsOf($report)->attendances]);

        $report = $this->generate($report);
        $this->assertSame([$this->stored($report, self::EVENT)->id, ActivityState::Gone], [$this->stored($report, 'g')->parent_id, $this->stored($report, 'g')->state]);
        $this->assertSame([2, 3, false], [$this->totalsOf($report)->activities, $this->totalsOf($report)->attendances, $this->totalsOf($report)->outdated]);

        $this->keep($report, 'g', false);
        $this->assertNull($this->stored($report, 'g')->parent_id);
        $this->hide($report, 'loose');
        $this->assertSame(1, $this->totalsOf($report)->activities);
    }

    /**
     * That it counted when the report was generated is stored with it, or its people would still be there
     */
    public function test_letting_go_of_a_game_kept_since_leaves_its_event_a_minimum_of_volunteers(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$this->account(), $this->account()])]);
        $other = $this->webGame('other', players: [$this->account()], directors: [$this->account()], eventId: self::EVENT);
        $this->web->read('game-tables.table', 'Partidas', [$other, $this->webGame('g', players: [$this->account()], directors: [$this->account(), $this->account()], eventId: self::EVENT)]);
        $report = $this->generate($this->report('2026'));
        $volunteers = fn (): array => [$this->activity($report, self::EVENT)->volunteers->count, $this->activity($report, self::EVENT)->volunteers->partial];
        $this->web->read('game-tables.table', 'Partidas', [$other]);
        $report = $this->generate($report);
        $this->assertSame([1, false], $volunteers());

        $this->keep($report, 'g');
        $this->assertSame([2, true], $volunteers());
        $report = $this->generate($report);
        $this->keep($report, 'g', false);
        $this->assertSame([1, true], $volunteers());
    }

    public function test_a_game_that_is_a_session_still_to_come_cannot_be_kept(): void
    {
        $report = $this->reportWithTwoGames();
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g2', 'Dos')]);
        $this->web->read('game-tables.campaign_session', 'Sesiones', [$this->webSession('g1', 'Sesión uno', [$this->account()], new ActivityCampaignDTO('c1', 'La Marca del Este'), at: '2026-07-14 11:00')]);
        $report = $this->generate($report);

        $this->assertFalse($this->activity($report, 'g1')->canBeKept());
        $this->assertRefused(ActivityChangedException::class, fn () => $this->keep($report, 'g1'));
    }

    public function test_a_corrected_game_that_becomes_a_session_leaves_its_corrections_behind_to_be_seen(): void
    {
        $report = $this->reportWithTwoGames();
        $this->correct($report, 'g1', new Corrections('Corregida', attendance: AttendanceCorrection::of(9)));
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g2', 'Dos')]);
        $this->web->read('game-tables.campaign_session', 'Sesiones', [$this->webSession('g1', 'Sesión uno', [$this->account()], new ActivityCampaignDTO('c1', 'La Marca del Este'), at: '2026-03-14 11:00')]);
        $report = $this->generate($report);

        $old = $this->service()->report($report->id)->activity($report->activities()->where('source', 'game-tables.table')->where('source_id', 'g1')->sole()->id);
        $new = $this->service()->report($report->id)->activity($report->activities()->where('source', 'game-tables.campaign_session')->sole()->id);
        $this->assertTrue($old?->hasUnusedInput());
        $this->assertSame([false, 'Corregida', 9], [$old->canBeKept(), $old->facts->title, $old->attendance->total]);
        $this->assertSame(['Sesión uno', 1], [$new?->facts->title, $new?->attendance->total]);
    }

    public function test_what_is_no_longer_there_is_said_as_such(): void
    {
        $report = $this->reportWithTwoGames();
        $missing = '019b0000-0000-7000-8000-0000000000ff';

        $this->assertNull($this->service()->report($report->id)->version($missing));
        $this->assertRefused(ActivityChangedException::class, fn () => $this->service()->hide($report->id, $missing, '0 '));
        $this->assertRefused(ActivityReportNotFoundException::class, fn () => $this->service()->addByHand($missing, $this->byHand('Mesa redonda')));
    }

    public function test_each_edition_is_read_with_its_own_people(): void
    {
        $this->web->read('game-tables.table', 'Partidas', array_map(fn (string $id): PeriodActivityDTO => $this->webGame($id, players: [$this->account(), $this->account()], directors: [$this->account()]), ['g1', 'g2', 'g3']));
        $report = $this->generate($this->report('2026'));
        $this->correct($report, 'g1', new Corrections, inExternal: false);
        $report = $this->generate($report);

        $this->assertSame([[4, 2], [6, 3]], array_map(fn (Edition $edition): array => [$this->totalsOf($report, $edition)->people, $this->totalsOf($report, $edition)->volunteers], [Edition::External, Edition::Members]));
    }

    public function test_deleting_takes_away_what_each_one_added_in_its_editions_until_it_is_generated_again(): void
    {
        $report = $this->reportWithTwoGames();
        $talk = $this->service()->addByHand($report->id, $this->byHand('Mesa redonda', values: new Corrections('Mesa redonda', attendance: AttendanceCorrection::of(20), volunteers: 2)));
        $outing = $this->service()->addByHand($report->id, new ActivityByHandDTO(PeriodActivityKind::Event, $this->at('2026-04-20 18:00'), null, new ActivityReviewDTO(new Corrections('Excursión', attendance: AttendanceCorrection::of(30), volunteers: 3), inExternal: false)));
        $report = $this->generate($report);
        $figures = fn (): array => array_map(fn (Edition $edition): array => [$this->totalsOf($report, $edition)->people, $this->totalsOf($report, $edition)->volunteers, $this->totalsOf($report, $edition)->outdated], [Edition::External, Edition::Members]);
        $before = $figures();
        $this->assertSame([[20, false], [30, false]], array_map(static fn (array $edition): array => [$edition[0], $edition[2]], $before));

        $this->service()->deleteByHand($report->id, $outing, $this->versionOf($report, $outing));
        $this->assertSame([20, false], [$figures()[0][0], $figures()[0][2]]);
        $this->assertTrue($figures()[1][2]);
        $this->assertLessThanOrEqual(20, $figures()[1][0]);

        $this->service()->deleteByHand($report->id, $talk, $this->versionOf($report, $talk));
        foreach ($figures() as [$people, $volunteers, $outdated]) {
            $this->assertTrue($outdated);
            $this->assertGreaterThanOrEqual(0, $people);
            $this->assertLessThanOrEqual(3, $people);
            $this->assertLessThanOrEqual(1, (int) $volunteers);
        }

        $this->generate($report);
        $this->assertSame([[3, 1, false], [3, 1, false]], $figures());
    }

    /**
     * In the storage zone the first minute of the year is still the day before
     */
    public function test_the_days_of_the_period_are_the_ones_of_the_clocks_of_the_site(): void
    {
        $this->travelTo($this->at('2027-02-01 10:00'));
        $report = $this->reportWithTwoGames();
        $first = $this->service()->addByHand($report->id, $this->byHand('El primer minuto', '2026-01-01 00:00'));
        $last = $this->service()->addByHand($report->id, $this->byHand('El último minuto', '2026-12-31 23:59'));
        $this->assertRefused(InvalidCorrectionException::class, fn () => $this->service()->addByHand($report->id, $this->byHand('Tarde', '2027-01-01 00:00')));

        $report = $this->generate($report);
        $this->assertSame([ActivityState::Current, ActivityState::Current], [$this->activity($report, $first)->web->state, $this->activity($report, $last)->web->state]);

        $report->forceFill(['starts_on' => '2026-01-02'])->save();
        $report = $this->generate($report);
        $this->assertSame([ActivityState::OutOfPeriod, ActivityState::Current], [$this->activity($report, $first)->web->state, $this->activity($report, $last)->web->state]);
    }

    public function test_what_was_hidden_with_its_event_does_not_come_out_when_the_event_goes(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$this->account()])]);
        $game = fn (?string $event): FakePeriodActivities => $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$this->account()], eventId: $event)]);
        $game(self::EVENT);
        $report = $this->generate($this->report('2026'));
        $this->hide($report, self::EVENT);

        $this->web->read('core.event', 'Eventos', []);
        $report = $this->generate($report);
        $this->assertSame([true, true, 0], [$this->activity($report, 'g')->isHidden, $this->activity($report, 'g')->formerEvent instanceof ActivityKey, $this->totalsOf($report)->activities]);

        // Deleted, the website keeps the game without saying its event, and the report still knows it
        $game(null);
        foreach (range(1, 2) as $time) {
            $report = $this->generate($report);
            $this->assertSame([true, self::EVENT, 0], [$this->activity($report, 'g')->isHidden, $this->stored($report, 'g')->event_id, $this->totalsOf($report)->activities], "Time {$time}");
        }

        // With the event back it left it for real: it comes out, and that is told until something of it is saved
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$this->account()])]);
        $report = $this->generate($report);
        $this->assertSame([false, true, 1], [$this->activity($report, 'g')->isHidden, $this->activity($report, 'g')->web->hasEscaped, $this->totalsOf($report)->activities]);
        $report = $this->generate($report);
        $this->assertTrue($this->activity($report, 'g')->web->hasEscaped);

        $this->correct($report, 'g', new Corrections);
        $this->assertFalse($this->activity($report, 'g')->web->hasEscaped);
        $this->assertFalse($this->activity($this->generate($report), 'g')->web->hasEscaped);
    }

    public function test_a_deleted_event_that_is_kept_counts_its_people_once(): void
    {
        [$ana, $luis, $eva] = [$this->account(), $this->account(), $this->account()];
        $held = function (?string $event) use ($ana, $luis): void {
            $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$ana], directors: [$luis], eventId: $event), $this->webGame('loose', players: [$ana])]);
        };
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$ana, $luis, $eva])]);
        $held(self::EVENT);
        $report = $this->generate($this->report('2026'));
        $figures = static fn (EditionTotals $totals): array => [$totals->activities, $totals->attendances, $totals->people, $totals->volunteers];
        $this->assertSame([2, 4, 3, 1], $figures($this->totalsOf($report)));

        $this->web->read('core.event', 'Eventos', []);
        $held(null);
        $report = $this->generate($report);
        $this->assertSame([2, 2], array_slice($figures($this->totalsOf($report)), 0, 2));

        $this->keep($report, self::EVENT);
        $this->assertSame(4, $this->totalsOf($report)->attendances);
        $report = $this->generate($report);
        $this->assertSame([2, 4, 3, 1], $figures($this->totalsOf($report)));
        $this->assertSame($this->stored($report, self::EVENT)->id, $this->stored($report, 'g')->parent_id);
    }

    public function test_once_its_event_is_shown_again_the_game_stands_on_its_own(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$this->account()])]);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$this->account()], eventId: self::EVENT)]);
        $report = $this->generate($this->report('2026'));
        $this->hide($report, self::EVENT);
        $this->web->read('core.event', 'Eventos', []);
        $report = $this->generate($report);

        $this->hide($report, self::EVENT, false);
        $this->assertSame([false, null, 1], [$this->activity($report, 'g')->isHidden, $this->activity($report, 'g')->formerEvent, $this->totalsOf($report)->activities]);
    }

    /**
     * What a report generated before has of its campaigns does not say in which sessions they were
     */
    public function test_the_migration_empties_the_players_of_the_campaigns_there_are(): void
    {
        $this->web->read('game-tables.campaign_session', 'Sesiones', [$this->webSession('s', 'Sesión uno', [$this->account(), $this->account()], new ActivityCampaignDTO('c1', 'La Marca del Este'))]);
        $report = $this->generate($this->report('2026'));
        $players = static fn (): array => DB::table('activity_report_campaigns')->pluck('players')->all();
        $this->assertSame([2, 2], $players());

        $migration = require __DIR__.'/../../database/migrations/2026_12_24_000005_tell_the_figures_of_each_edition_of_activity_reports.php';
        $migration->down();
        $this->assertSame([2], $players());
        $migration->up();

        $this->assertSame([null], $players());
        $this->assertSame([0], DB::table('activity_report_campaigns')->pluck('players_partial')->map(static fn (mixed $partial): int => (int) $partial)->all());
        $campaign = $this->service()->report($report->id)->campaigns(Edition::Members)[0];
        // The ones of its busiest session, said as a minimum
        $this->assertSame([1, 2, true], [$campaign->sessions, $campaign->players, $campaign->partial]);
    }

    private function reportWithTwoGames(): ActivityReportModel
    {
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('g1', 'Uno', [$this->account(), $this->account()], directors: [$this->account()]),
            $this->webGame('g2', 'Dos', [$this->account()]),
        ]);

        return $this->generate($this->report('2026'));
    }

    private function service(): ActivityReviewServiceInterface
    {
        return $this->app->make(ActivityReviewServiceInterface::class);
    }

    private function byHand(string $title, string $at = '2026-03-20 18:00', ?Corrections $values = null): ActivityByHandDTO
    {
        return new ActivityByHandDTO(PeriodActivityKind::Event, $this->at($at), null, new ActivityReviewDTO($values ?? new Corrections($title)));
    }

    private function correct(ActivityReportModel $report, string $sourceId, Corrections $corrections, bool $inExternal = true): void
    {
        $id = $this->stored($report, $sourceId)->id;
        $this->service()->correct($report->id, $id, $this->versionOf($report, $id), new ActivityReviewDTO($corrections, $inExternal));
    }

    private function hide(ActivityReportModel $report, string $sourceId, bool $hidden = true): void
    {
        $id = $this->stored($report, $sourceId)->id;
        $this->service()->hide($report->id, $id, $this->versionOf($report, $id), $hidden);
    }

    private function keep(ActivityReportModel $report, string $sourceId, bool $kept = true): void
    {
        $id = $this->stored($report, $sourceId)->id;
        $this->service()->keep($report->id, $id, $this->versionOf($report, $id), $kept);
    }

    private function versionOf(ActivityReportModel $report, string $id): string
    {
        return $this->service()->report($report->id)->version($id) ?? $this->fail('There is no such activity');
    }

    private function activity(ActivityReportModel $report, string $sourceId): ReviewedActivity
    {
        return $this->service()->report($report->id)->activity($this->stored($report, $sourceId)->id) ?? $this->fail('There is no such activity');
    }

    /**
     * @param  class-string<Throwable>  $exception
     */
    private function assertRefused(string $exception, Closure $write): void
    {
        try {
            $write();
        } catch (Throwable $refused) {
            $this->assertInstanceOf($exception, $refused);

            return;
        }

        $this->fail('It was written');
    }

    private function rowsOf(string $table): string
    {
        return DB::table($table)->orderBy($table === 'activity_report_reviews' ? 'activity_id' : 'id')->get()->toJson();
    }
}
