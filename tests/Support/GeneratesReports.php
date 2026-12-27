<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Support;

use App\Application\Authorization\Services\AssociationMemberHistoryInterface;
use App\Application\EventParticipants\DTOs\EventGuestDTO;
use App\Application\EventParticipants\DTOs\EventParticipantsResultDTO;
use App\Application\EventParticipants\Services\EventParticipantsInterface;
use App\Application\PeriodActivities\DTOs\ActivityAttendanceDTO;
use App\Application\PeriodActivities\DTOs\ActivityCampaignDTO;
use App\Application\PeriodActivities\DTOs\ActivityPeopleDTO;
use App\Application\PeriodActivities\DTOs\ActivityPriceDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Application\PeriodActivities\Services\PeriodActivitiesInterface;
use App\Application\PeriodTotals\Services\PeriodTotalsInterface;
use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;
use Modules\ActivityReport\Application\Services\ReportGenerationServiceInterface;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Tests\Support\Authorization\FakeAssociationMemberHistory;
use Tests\Support\PeriodActivities\FakePeriodActivities;
use Tests\Support\PeriodTotals\FakePeriodTotals;

/**
 * Generates reports with the web faked at the core's contracts: what each source gives, who attended
 * each event, who was a member and how much there was of what the modules count. The queue runs at once unless the test says otherwise.
 */
trait GeneratesReports
{
    protected FakePeriodActivities $web;

    protected FakeEventParticipants $participants;

    protected FakeAssociationMemberHistory $members;

    protected FakePeriodTotals $periodTotals;

    protected function fakeWeb(): void
    {
        $this->web = new FakePeriodActivities;
        $this->participants = new FakeEventParticipants;
        $this->members = new FakeAssociationMemberHistory;
        $this->periodTotals = new FakePeriodTotals;
        $this->app->instance(PeriodActivitiesInterface::class, $this->web);
        $this->app->instance(EventParticipantsInterface::class, $this->participants);
        $this->app->instance(AssociationMemberHistoryInterface::class, $this->members);
        $this->app->instance(PeriodTotalsInterface::class, $this->periodTotals);
    }

    protected function generate(ActivityReportModel $report): ActivityReportModel
    {
        $this->app->make(ReportGenerationServiceInterface::class)->request($report->id);

        return $report->refresh();
    }

    /**
     * @param  list<string>  $accounts
     */
    protected function webEvent(string $id, string $title = 'Jornadas', array $accounts = [], int $guests = 0, int $unidentified = 0, string $at = '2026-03-14 10:00'): PeriodActivityDTO
    {
        $this->participants->events[$id] = EventParticipantsResultDTO::read(
            $accounts,
            array_map(static fn (int $guest): EventGuestDTO => new EventGuestDTO("core:{$id}-{$guest}", "Invitado {$guest}", "guest{$guest}@example.com"), $guests === 0 ? [] : range(1, $guests)),
            $unidentified,
        );

        return new PeriodActivityDTO(
            id: $id,
            kind: PeriodActivityKind::Event,
            title: $title,
            startsAt: $this->at($at),
            endsAt: $this->at($at)->modify('+8 hours'),
            attendance: ActivityAttendanceDTO::unknown(),
            volunteers: null,
            place: 'Local',
            price: ActivityPriceDTO::free(),
            access: PeriodActivityAccess::Open,
        );
    }

    /**
     * @param  list<string>  $players
     * @param  list<string>  $directors  without any, who ran it is not known
     */
    protected function webGame(string $id, string $title = 'Partida', array $players = [], int $guests = 0, int $unidentified = 0, array $directors = [], ?string $eventId = null, string $at = '2026-03-14 11:00', ?string $place = null): PeriodActivityDTO
    {
        return new PeriodActivityDTO(
            id: $id,
            kind: PeriodActivityKind::GameSession,
            title: $title,
            startsAt: $this->at($at),
            endsAt: null,
            attendance: ActivityAttendanceDTO::actual(new ActivityPeopleDTO($players, $guests, $unidentified)),
            volunteers: $directors === [] ? null : new ActivityPeopleDTO($directors),
            place: $place,
            eventId: $eventId,
            access: PeriodActivityAccess::MembersOnly,
        );
    }

    /**
     * @param  list<string>  $players
     */
    protected function webSession(string $id, string $title, array $players, ActivityCampaignDTO $campaign, string $at = '2026-04-10 18:00', int $guests = 0, int $unidentified = 0): PeriodActivityDTO
    {
        return new PeriodActivityDTO(
            id: $id,
            kind: PeriodActivityKind::CampaignSession,
            title: $title,
            startsAt: $this->at($at),
            endsAt: null,
            attendance: ActivityAttendanceDTO::actual(new ActivityPeopleDTO($players, $guests, $unidentified)),
            volunteers: new ActivityPeopleDTO([Str::uuid7()->toString()]),
            campaign: $campaign,
        );
    }

    protected function stored(ActivityReportModel $report, string $sourceId): ActivityReportActivityModel
    {
        $activity = $report->activities()->where('source_id', $sourceId)->first();
        $this->assertInstanceOf(ActivityReportActivityModel::class, $activity);

        return $activity;
    }

    /**
     * A wall time as people read it
     */
    protected function at(string $wallTime): DateTimeImmutable
    {
        return new DateTimeImmutable($wallTime, new DateTimeZone('Europe/Madrid'));
    }

    protected function account(): string
    {
        return Str::uuid7()->toString();
    }
}
