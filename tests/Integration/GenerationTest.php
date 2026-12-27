<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use App\Application\Authorization\DTOs\MemberMovementDTO;
use App\Application\Authorization\DTOs\MembersByAgeDTO;
use App\Application\EventParticipants\DTOs\EventParticipantsResultDTO;
use App\Application\EventParticipants\Services\EventParticipantSourceRegistryInterface;
use App\Application\PeriodActivities\DTOs\ActivityCampaignDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use App\Domain\Authorization\Exceptions\AssociationMemberHistoryUnavailableException;
use App\Domain\Authorization\ValueObjects\AgeBands;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\PeriodActivities\AttendanceBasis;
use Illuminate\Support\Facades\DB;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\AttendanceNotice;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportDraftModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use Modules\ActivityReport\Tests\Support\RegistrationSource;
use Tests\Support\Modules\ModuleTestCase;

/**
 * A report generated from what the core's contracts answer, and what is stored of it
 */
final class GenerationTest extends ModuleTestCase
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

    public function test_the_activities_come_with_their_figures(): void
    {
        [$ana, $luis, $eva] = [$this->account(), $this->account(), $this->account()];
        $this->members->member($ana)->member($luis, from: '2026-04-01');
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, 'Jornadas', [$ana, $luis, $eva], guests: 2, unidentified: 1)]);
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('inside', players: [$ana], directors: [$eva], eventId: self::EVENT),
            $this->webGame('loose', 'Suelta', [$ana, $luis], guests: 1, directors: [$ana], at: '2026-05-01 00:30'),
        ]);

        $report = $this->generate($this->report('2026'));

        $this->assertSame(ReportStatus::Draft, $report->status);
        $this->assertTrue($report->generated_at?->equalTo($this->at('2026-06-15 10:00')));
        $this->assertNull($report->generation_id);

        $event = $this->stored($report, self::EVENT);
        $this->assertSame([6, 1, 4, 1], [$event->attendees, $event->attendees_members, $event->attendees_non_members, $event->attendees_no_data]);
        $this->assertSame(AttendanceBasis::ConfirmedRegistrations, $event->attendance_basis);
        $this->assertSame(1, $event->volunteers);
        $this->assertSame([0, 0, 'Local'], [$event->member_price_cents, $event->non_member_price_cents, $event->place]);
        $this->assertSame($event->id, $this->stored($report, 'inside')->parent_id);

        $loose = $this->stored($report, 'loose');
        $this->assertSame([3, 2, 1], [$loose->attendees, $loose->attendees_members, $loose->attendees_non_members]);
        $this->assertTrue($loose->starts_at->equalTo($this->at('2026-05-01 00:30')));

        $draft = $report->draft;
        $this->assertInstanceOf(ActivityReportDraftModel::class, $draft);
        // Three accounts, and three people at the loose game: the event may count somebody twice
        $this->assertSame([2, 9, 3, 5, 1, 3, 2, 0], [$this->totalsOf($report)->activities, $this->totalsOf($report)->attendances, $this->totalsOf($report)->members, $this->totalsOf($report)->nonMembers, $this->totalsOf($report)->noData, $this->totalsOf($report)->people, $this->totalsOf($report)->volunteers, $this->totalsOf($report)->withoutAttendance]);
        $this->assertSame([3, 0, 2, 1], [$this->totalsOf($report)->guestAttendances, $this->totalsOf($report)->guestVolunteers, $event->attendees_guests, $loose->attendees_guests]);
        // Each day as people read it, once
        $this->assertSame(['2026-03-14', '2026-05-01'], array_column($this->members->askedMembers, 'day'));
    }

    public function test_the_period_asked_for_goes_from_midnight_to_midnight_on_the_clocks_of_the_site(): void
    {
        $this->generate($this->report('2026'));

        $this->assertCount(1, $this->web->asked);
        $this->assertEquals($this->at('2026-01-01 00:00'), $this->web->asked[0]->start);
        $this->assertEquals($this->at('2027-01-01 00:00'), $this->web->asked[0]->end);
    }

    public function test_only_what_has_started_comes_in_and_the_rest_is_counted(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('now', players: [$this->account()], at: '2026-06-15 10:00'),
            $this->webGame('in-a-minute', players: [$this->account()], at: '2026-06-15 10:01'),
            $this->webGame('autumn', players: [$this->account()], at: '2026-10-01 18:00'),
        ]);

        $report = $this->generate($this->report('2026'));

        $this->assertSame(['now'], $report->activities()->pluck('source_id')->all());
        $this->assertSame([1, 1, 2], [$this->totalsOf($report)->activities, $this->totalsOf($report)->attendances, $report->draft?->upcoming]);
    }

    public function test_an_event_nobody_registered_for_or_that_cannot_be_read_has_no_figure(): void
    {
        $other = '019b0000-0000-7000-8000-0000000000e2';
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT), $this->webEvent($other)]);
        $this->participants->events[$other] = EventParticipantsResultDTO::failed();

        $report = $this->generate($this->report('2026'));

        foreach ([self::EVENT => AttendanceNotice::NobodyRecorded, $other => AttendanceNotice::Unreadable] as $id => $notice) {
            $event = $this->stored($report, $id);
            $this->assertSame([null, null, null, null], [$event->attendees, $event->attendees_members, $event->attendees_non_members, $event->attendees_no_data]);
            $this->assertSame([AttendanceBasis::Unknown, $notice], [$event->attendance_basis, $event->attendance_notice]);
        }
        $this->assertSame([2, null, null, 2], [$this->totalsOf($report)->activities, $this->totalsOf($report)->attendances, $this->totalsOf($report)->people, $this->totalsOf($report)->withoutAttendance]);
    }

    /**
     * Everybody left the site or had their data erased: they still attended
     */
    public function test_an_event_whose_attendees_can_all_no_longer_be_identified_has_a_figure(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, unidentified: 7)]);

        $event = $this->stored($this->generate($this->report('2026')), self::EVENT);

        $this->assertSame([7, 0, 0, 7, 7, 0], [$event->attendees, $event->attendees_members, $event->attendees_non_members, $event->attendees_no_data, $event->attendees_unidentified, $event->attendees_least_people]);
        $this->assertNull($event->attendance_notice);
    }

    public function test_with_modules_that_do_not_run_nobody_can_say_that_nobody_registered(): void
    {
        foreach (['inactive', 'uninstalled'] as $how) {
            $this->fakeWeb();
            $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT)])->{$how}('game-tables');

            $report = $this->generate($this->report('2026'));

            $this->assertSame(AttendanceNotice::NobodyFound, $this->stored($report, self::EVENT)->attendance_notice);
            $report->delete();
        }
    }

    public function test_an_event_keeps_its_figure_when_a_module_that_gave_it_is_turned_off(): void
    {
        $sources = $this->app->make(EventParticipantSourceRegistryInterface::class);
        $sources->register(RegistrationSource::class, 'game-tables');
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$this->account(), $this->account()])]);
        $report = $this->generate($this->report('2026'));
        $this->assertSame(['game-tables'], $this->stored($report, self::EVENT)->attendance_modules);

        $sources->unregisterModule('game-tables');
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT)])->inactive('game-tables');
        $report = $this->generate($report);

        $event = $this->stored($report, self::EVENT);
        $this->assertSame([2, 2, AttendanceNotice::ModuleMissing, ['game-tables']], [$event->attendees, $event->attendees_least_people, $event->attendance_notice, $event->attendance_modules]);
        $this->assertSame([2, 2, true], [$this->totalsOf($report)->attendances, $this->totalsOf($report)->people, $this->totalsOf($report)->partial]);
    }

    public function test_generating_again_writes_on_the_same_rows_and_deletes_none(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('stays', players: [$this->account()]), $this->webGame('goes', players: [$this->account()])]);
        $report = $this->generate($this->report('2026'));
        $id = $this->stored($report, 'stays')->id;

        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('stays', 'Otro título', [$this->account(), $this->account()]), $this->webGame('comes')]);
        $report = $this->generate($report);

        $stays = $this->stored($report, 'stays');
        $this->assertSame([$id, 'Otro título', 2], [$stays->id, $stays->title, $stays->attendees]);
        $this->assertSame(ActivityState::Gone, $this->stored($report, 'goes')->state);
        $this->assertSame([3, 2], [$report->activities()->count(), $this->totalsOf($report)->activities]);
        $this->assertSame(1, ActivityReportDraftModel::query()->count());
    }

    public function test_a_source_that_fails_or_is_missing_keeps_its_activities_and_is_said(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$this->account()])]);
        $this->web->read('un-modulo-caido.table', 'Partidas', [$this->webGame('g', players: [$this->account()], eventId: self::EVENT)]);
        $this->web->read('un-modulo-apagado.tournament', 'Torneos', [$this->webGame('t', players: [$this->account()])]);
        $report = $this->generate($this->report('2026'));

        $this->travel(1)->days();
        $this->fakeWeb();
        $this->web->failed('core.event', 'Eventos')->unavailable('un-modulo-caido')->inactive('un-modulo-apagado')->uninstalled('Reservas');
        $report = $this->generate($report);

        $this->assertSame([ActivityState::Kept], $report->activities->pluck('state')->unique()->values()->all());
        $this->assertSame($this->stored($report, self::EVENT)->id, $this->stored($report, 'g')->parent_id);
        $draft = $report->draft;
        $this->assertInstanceOf(ActivityReportDraftModel::class, $draft);
        $this->assertSame([2, 2, true], [$this->totalsOf($report)->activities, $this->totalsOf($report)->attendances, $this->totalsOf($report)->partial]);
        $this->assertSame(['core.event' => 'failed', 'un-modulo-apagado.tournament' => 'missing', 'un-modulo-caido.table' => 'failed'], array_column($draft->sources, 'outcome', 'type'));
        $this->assertSame(['Eventos', 'Torneos', 'Partidas'], array_column($draft->sources, 'label'));
        $this->assertSame([['un-modulo-caido'], ['un-modulo-apagado'], ['Reservas'], false], [$draft->unavailable_modules, $draft->inactive_modules, $draft->uninstalled_modules, $draft->modules_unreadable]);
    }

    public function test_members_are_asked_in_batches_and_people_nobody_knows_about_are_no_data(): void
    {
        $accounts = array_map($this->account(...), range(1, 501));
        $this->members->unknown($accounts[0]);
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('big', players: $accounts, unidentified: 1),
            $this->webGame('same-day', players: [$accounts[0]], at: '2026-03-14 20:00'),
        ]);

        $report = $this->generate($this->report('2026'));

        $this->assertSame([500, 1], array_map(static fn (array $asked): int => count($asked['accounts']), $this->members->askedMembers));
        $big = $this->stored($report, 'big');
        $this->assertSame([502, 0, 500, 2], [$big->attendees, $big->attendees_members, $big->attendees_non_members, $big->attendees_no_data]);
        $this->assertTrue($report->draft?->membership_approximate);
    }

    public function test_a_member_history_that_cannot_be_read_never_stops_the_generation(): void
    {
        $this->members->movement = MemberMovementDTO::known(10, 3, 2, 11, MembershipDay::fromString('2026-06-15'), AssociationMemberCountSource::Register, true, new MembersByAgeDTO(AgeBands::startingAt(0, 14, 31), [1, 4, 5], 1));
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$this->account()], guests: 1), $this->webGame('later', players: [$this->account()], at: '2026-05-01 10:00')]);
        $report = $this->generate($this->report('2026'));

        $this->assertMovement($report, [10, 3, 2, 11, false]);
        $this->assertSame([['from' => 0, 'to' => 13, 'count' => 1], ['from' => 14, 'to' => 30, 'count' => 4], ['from' => 31, 'to' => null, 'count' => 5]], $report->draft?->members_by_age);
        $this->assertSame([1, true, '2026-06-15', AssociationMemberCountSource::Register], [$report->draft->members_without_age, $report->draft->members_approximate, $report->draft->members_closing_day?->format('Y-m-d'), $report->draft->members_source]);

        $this->members->failure = AssociationMemberHistoryUnavailableException::historyUnreadable();
        $this->members->askedMembers = [];
        $report = $this->generate($report);

        // Of the same period: the figures known before, and it is said
        $this->assertMovement($report, [10, 3, 2, 11, true]);
        $this->assertTrue($report->draft?->membership_unreadable);
        $this->assertSame([2, 0, 1, 1], [$this->stored($report, 'g')->attendees, $this->stored($report, 'g')->attendees_members, $this->stored($report, 'g')->attendees_non_members, $this->stored($report, 'g')->attendees_no_data]);
        $this->assertCount(1, $this->members->askedMembers, 'It is not asked again after a failure');

        $report->forceFill(['ends_on' => '2026-09-30'])->save();
        $this->assertMovement($this->generate($report), [null, null, null, null, true]);
    }

    public function test_what_is_not_known_of_the_members_says_why(): void
    {
        $this->members->movement = MemberMovementDTO::closingOnly(48, MembershipDay::fromString('2026-06-15'), AssociationMemberCountSource::Role, true, MemberHistoryGap::BeforeHistory);
        $this->members->gap = MemberHistoryGap::BeforeHistory;
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$this->account()])]);

        $report = $this->generate($this->report('2026'));

        $this->assertMovement($report, [null, null, null, 48, false]);
        $this->assertSame(MemberHistoryGap::BeforeHistory, $report->draft?->members_gap);
        $this->assertSame(['before_history'], $report->draft->membership_gaps);
        $this->assertSame(1, $this->stored($report, 'g')->attendees_no_data);
    }

    public function test_campaigns_keep_their_sessions_and_players(): void
    {
        [$ana, $luis] = [$this->account(), $this->account()];
        $this->members->member($ana);
        $campaign = new ActivityCampaignDTO('c1', 'La Marca del Este');
        $this->web->read('game-tables.campaign_session', 'Sesiones de campaña', [
            $this->webSession('s1', 'Uno', [$ana, $luis], $campaign),
            $this->webSession('s2', 'Dos', [$ana], $campaign, '2026-05-10 18:00'),
        ]);

        $report = $this->generate($this->generate($this->report('2026')));

        // One for each edition, the same while nothing is hidden
        $this->assertCount(2, $report->campaigns);
        $stored = $report->campaigns->firstOrFail();
        $this->assertSame(['La Marca del Este', 2, 0, 2, 1, 1, 0, false], [$stored->title, $stored->sessions, $stored->sessions_in_events, $stored->players, $stored->players_members, $stored->players_non_members, $stored->players_no_data, $stored->players_partial]);
        $this->assertSame([2, 3, 2], [$this->totalsOf($report)->activities, $this->totalsOf($report)->attendances, $this->totalsOf($report)->people]);

        $this->fakeWeb();
        $this->web->failed('game-tables.campaign_session', 'Sesiones de campaña');
        $this->assertSame(2, $this->generate($report)->campaigns->firstOrFail()->players);

        // The same sessions, but there may be others in a longer period
        $report->forceFill(['starts_on' => '2025-12-01'])->save();
        $this->assertSame([2, null], [$this->generate($report)->campaigns->firstOrFail()->sessions, $report->refresh()->campaigns->firstOrFail()->players]);
    }

    public function test_deleting_a_report_deletes_everything_it_holds(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT)]);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', eventId: self::EVENT)]);
        $report = $this->generate($this->report('2026'));

        $report->delete();

        $this->assertSame([0, 0], [ActivityReportActivityModel::query()->count(), ActivityReportDraftModel::query()->count()]);
    }

    public function test_the_queries_grow_neither_with_the_activities_nor_with_the_people(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g0', players: [$this->account()])]);
        $few = $this->queriesOf(fn () => $this->generate($this->report('2026')));

        $this->web->read('game-tables.table', 'Partidas', array_map(fn (int $game): PeriodActivityDTO => $this->webGame("g{$game}", players: [$this->account(), $this->account()]), range(1, 150)));
        $many = $this->queriesOf(fn () => $this->generate($this->report('2025', '2025-01-01', '2026-05-31')));

        $this->assertSame($few, $many);
    }

    /**
     * @param  array{int|null, int|null, int|null, int|null, bool}  $figures
     */
    private function assertMovement(ActivityReportModel $report, array $figures): void
    {
        $draft = $report->draft;
        $this->assertInstanceOf(ActivityReportDraftModel::class, $draft);
        $this->assertSame($figures, [$draft->members_opening, $draft->members_joined, $draft->members_left, $draft->members_closing, $draft->members_unreadable]);
    }

    private function queriesOf(callable $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();

        return count(DB::getQueryLog());
    }
}
