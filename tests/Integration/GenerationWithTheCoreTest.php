<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\EventParticipants\DTOs\EventGuestDTO;
use App\Application\EventParticipants\DTOs\EventParticipantsDTO;
use App\Application\EventParticipants\Services\EventParticipantSourceRegistryInterface;
use App\Application\PeriodActivities\DTOs\ActivityAttendanceDTO;
use App\Application\PeriodActivities\DTOs\ActivityPeopleDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Application\PeriodActivities\Services\PeriodActivitySourceRegistryInterface;
use App\Domain\PeriodActivities\PeriodActivityKind;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\ActivityReport\Application\Services\ReportGenerationServiceInterface;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\AttendanceNotice;
use Modules\ActivityReport\Domain\Draft\SourceOutcome;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\RegistrationSource;
use RuntimeException;
use Tests\Support\EventParticipants\FakeEventParticipantSource;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\PeriodActivities\FakePeriodActivitySource;

/**
 * With the core's own readers: its events, its accounts, its association role, and sources registered
 * as a module's would be
 */
final class GenerationWithTheCoreTest extends ModuleTestCase
{
    use CreatesActivityReports;

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    private RegistrationSource $registrations;

    protected function setUp(): void
    {
        parent::setUp();

        // Midday, far from the change of day and of year
        $this->travelTo('2026-06-15 12:00:00');
        $this->registrations = new RegistrationSource;
        $this->app->instance(RegistrationSource::class, $this->registrations);
        $this->app->make(EventParticipantSourceRegistryInterface::class)->register(RegistrationSource::class);
    }

    public function test_events_accounts_and_members_come_from_the_core(): void
    {
        $member = $this->memberOfTheAssociation();
        $other = UserModel::factory()->create();
        $anonymized = UserModel::factory()->create(['anonymized_at' => now()]);
        $event = $this->event('Jornadas de primavera');
        $this->registrations->set($event->id, new EventParticipantsDTO([$member->id, $other->id, $anonymized->id], [new EventGuestDTO('1', 'Invitada', 'guest@example.com')]));
        $this->games(new PeriodActivityDTO(
            id: 'g1',
            kind: PeriodActivityKind::GameSession,
            title: 'Partida del evento',
            startsAt: now()->subHour()->toDateTimeImmutable(),
            endsAt: null,
            attendance: ActivityAttendanceDTO::actual(new ActivityPeopleDTO([$member->id, $anonymized->id])),
            volunteers: new ActivityPeopleDTO([$other->id]),
            eventId: $event->id,
        ));

        $report = $this->generateThisYear();

        $stored = $report->activities()->where('source', 'core.event')->sole();
        $this->assertSame(['Jornadas de primavera', $event->id, ActivityState::Current], [$stored->title, $stored->source_id, $stored->state]);
        $this->assertSame([4, 1, 2, 1, 1], [$stored->attendees, $stored->attendees_members, $stored->attendees_non_members, $stored->attendees_no_data, $stored->volunteers]);
        $game = $report->activities()->where('source_id', 'g1')->sole();
        $this->assertSame([$stored->id, 2, 1, 0, 1], [$game->parent_id, $game->attendees, $game->attendees_members, $game->attendees_non_members, $game->attendees_no_data]);
        $this->assertSame([1, 4], [$this->totalsOf($report)->activities, $this->totalsOf($report)->attendances]);
        // The role tells who is a member now
        $this->assertSame(1, $report->draft?->members_closing);
    }

    public function test_a_source_that_breaks_costs_neither_the_others_nor_what_it_gave(): void
    {
        $event = $this->event('Torneo de otoño');
        $this->registrations->set($event->id, new EventParticipantsDTO([UserModel::factory()->create()->id]));
        $this->games(new PeriodActivityDTO('g1', PeriodActivityKind::GameSession, 'Partida', now()->subHour()->toDateTimeImmutable(), null, ActivityAttendanceDTO::actual(new ActivityPeopleDTO(guests: 4)), null));
        $report = $this->generateThisYear();

        $this->app->instance('activity-report-tests.games', new FakePeriodActivitySource('activity-report.game', failure: new RuntimeException('broken'), label: 'Partidas'));
        $this->app->instance(RegistrationSource::class, new class extends FakeEventParticipantSource
        {
            #[\Override]
            public function participantsOf(string $eventId): EventParticipantsDTO
            {
                throw new RuntimeException('broken');
            }
        });
        $report = $this->generateThisYear($report);

        $this->assertSame([ActivityState::Kept, 4], [$report->activities()->where('source_id', 'g1')->sole()->state, $report->activities()->where('source_id', 'g1')->sole()->attendees]);
        $stored = $report->activities()->where('source', 'core.event')->sole();
        $this->assertSame([ActivityState::Current, 1, AttendanceNotice::Earlier], [$stored->state, $stored->attendees, $stored->attendance_notice]);
        $this->assertSame(SourceOutcome::Failed->value, array_column($report->draft->sources ?? [], 'outcome', 'type')['activity-report.game']);
    }

    private function games(PeriodActivityDTO $game): void
    {
        $this->app->instance('activity-report-tests.games', new FakePeriodActivitySource('activity-report.game', [$game], label: 'Partidas'));
        $this->app->make(PeriodActivitySourceRegistryInterface::class)->register('activity-report-tests.games', 'activity-report');
    }

    private function event(string $title): EventModel
    {
        return EventModel::factory()->published()->create(['title' => $title, 'start_date' => now()->subHours(2), 'end_date' => now()->addHour()]);
    }

    private function memberOfTheAssociation(): UserModel
    {
        $role = RoleModel::query()->firstOrCreate(['name' => 'socio'], ['display_name' => 'Socio']);
        $member = UserModel::factory()->create();
        $this->app->make(AuthorizationServiceInterface::class)->assignRole($member, $role->name);

        return $member;
    }

    private function generateThisYear(?ActivityReportModel $report = null): ActivityReportModel
    {
        $report ??= $this->report(now()->format('Y'));
        $this->app->make(ReportGenerationServiceInterface::class)->request($report->id);

        return $report->refresh();
    }
}
