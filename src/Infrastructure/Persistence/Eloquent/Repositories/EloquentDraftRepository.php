<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\ActivityReport\Domain\Draft\ActivityFacts;
use Modules\ActivityReport\Domain\Draft\ActivityKey;
use Modules\ActivityReport\Domain\Draft\AttendanceFigures;
use Modules\ActivityReport\Domain\Draft\CampaignFigures;
use Modules\ActivityReport\Domain\Draft\EarlierDraft;
use Modules\ActivityReport\Domain\Draft\GeneratedDraft;
use Modules\ActivityReport\Domain\Draft\MemberFigures;
use Modules\ActivityReport\Domain\Draft\ReportActivity;
use Modules\ActivityReport\Domain\Draft\SourceAnswer;
use Modules\ActivityReport\Domain\Draft\SourceOutcome;
use Modules\ActivityReport\Domain\Draft\VolunteerFigures;
use Modules\ActivityReport\Domain\Repositories\DraftRepositoryInterface;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportCampaignModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportDraftModel;

/**
 * Written in batches, so the queries do not grow with each activity
 */
final readonly class EloquentDraftRepository implements DraftRepositoryInterface
{
    private const int ROWS_AT_ONCE = 200;

    public function earlier(string $reportId): EarlierDraft
    {
        $draft = ActivityReportDraftModel::query()->find($reportId);

        return new EarlierDraft(
            activities: $this->activities($reportId),
            campaigns: array_values(ActivityReportCampaignModel::query()->where('report_id', $reportId)->get()->map($this->toCampaign(...))->all()),
            sources: $draft instanceof ActivityReportDraftModel ? $this->sources($draft) : [],
            members: $draft instanceof ActivityReportDraftModel ? $this->toMembers($draft) : null,
            period: $draft instanceof ActivityReportDraftModel ? ReportPeriod::between($draft->starts_on, $draft->ends_on) : null,
        );
    }

    public function store(string $reportId, GeneratedDraft $generated): void
    {
        $this->storeActivities($reportId, $generated->draft->activities);
        $this->storeCampaigns($reportId, $generated->draft->campaigns);
        $this->storeDraft($reportId, $generated);
    }

    /**
     * @return list<ReportActivity>
     */
    private function activities(string $reportId): array
    {
        $models = ActivityReportActivityModel::query()->where('report_id', $reportId)->orderBy('starts_at')->orderBy('id')->get()->keyBy('id');

        return array_values($models->map(function (ActivityReportActivityModel $model) use ($models): ReportActivity {
            $parent = $model->parent_id === null ? null : $models->get($model->parent_id);

            return new ReportActivity(
                facts: new ActivityFacts(
                    key: $this->keyOf($model),
                    kind: $model->kind,
                    title: $model->title,
                    startsAt: $model->starts_at->toDateTimeImmutable(),
                    endsAt: $model->ends_at?->toDateTimeImmutable(),
                    place: $model->place,
                    eventId: $model->event_id,
                    campaignId: $model->campaign_id,
                    campaignTitle: $model->campaign_title,
                    gameSystemId: $model->game_system_id,
                    gameSystemName: $model->game_system_name,
                    memberCents: $model->member_price_cents,
                    nonMemberCents: $model->non_member_price_cents,
                    access: $model->access,
                ),
                state: $model->state,
                attendance: AttendanceFigures::restore(
                    $model->attendance_basis,
                    $model->attendees,
                    $model->attendees_members,
                    $model->attendees_non_members,
                    $model->attendees_no_data,
                    $model->attendees_guests,
                    $model->attendees_unidentified,
                    $model->attendees_least_people,
                    $model->attendance_notice,
                    $model->attendance_modules,
                ),
                volunteers: new VolunteerFigures($model->volunteers, $model->volunteers_partial, $model->volunteers_own, $model->volunteers_guests),
                parent: $parent instanceof ActivityReportActivityModel ? $this->keyOf($parent) : null,
            );
        })->all());
    }

    private function keyOf(ActivityReportActivityModel $model): ActivityKey
    {
        return new ActivityKey($model->source, $model->source_id);
    }

    /**
     * On the row each activity already has. The ones that hold others go first, so the ones within
     * them find their row.
     *
     * @param  list<ReportActivity>  $activities
     */
    private function storeActivities(string $reportId, array $activities): void
    {
        $ids = [];
        foreach (ActivityReportActivityModel::query()->where('report_id', $reportId)->get(['id', 'source', 'source_id']) as $stored) {
            $ids[$this->keyOf($stored)->value()] = $stored->id;
        }

        foreach ($activities as $activity) {
            $ids[$activity->facts->key->value()] ??= Str::uuid7()->toString();
        }

        $now = $this->instant(Carbon::now());
        $holding = array_filter($activities, static fn (ReportActivity $activity): bool => ! $activity->parent instanceof ActivityKey);
        $within = array_filter($activities, static fn (ReportActivity $activity): bool => $activity->parent instanceof ActivityKey);

        foreach ([$holding, $within] as $group) {
            foreach (array_chunk($group, self::ROWS_AT_ONCE) as $chunk) {
                $rows = array_map(fn (ReportActivity $activity): array => [
                    'id' => $ids[$activity->facts->key->value()],
                    'report_id' => $reportId,
                    'source' => $activity->facts->key->source,
                    'source_id' => $activity->facts->key->id,
                    ...$this->written($activity, $ids),
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk);

                ActivityReportActivityModel::query()->upsert(
                    $rows,
                    ['report_id', 'source', 'source_id'],
                    array_values(array_diff(array_keys($rows[0]), ['id', 'report_id', 'source', 'source_id', 'created_at'])),
                );
            }
        }
    }

    /**
     * @param  array<string, string>  $ids
     * @return array<string, bool|int|string|null>
     */
    private function written(ReportActivity $activity, array $ids): array
    {
        $facts = $activity->facts;

        return [
            'state' => $activity->state->value,
            'parent_id' => $activity->parent instanceof ActivityKey ? $ids[$activity->parent->value()] : null,
            'kind' => $facts->kind->value,
            'title' => $facts->title,
            'starts_at' => $this->instant($facts->startsAt),
            'ends_at' => $facts->endsAt instanceof DateTimeImmutable ? $this->instant($facts->endsAt) : null,
            'place' => $facts->place,
            'event_id' => $facts->eventId,
            'campaign_id' => $facts->campaignId,
            'campaign_title' => $facts->campaignTitle,
            'game_system_id' => $facts->gameSystemId,
            'game_system_name' => $facts->gameSystemName,
            'member_price_cents' => $facts->memberCents,
            'non_member_price_cents' => $facts->nonMemberCents,
            'access' => $facts->access?->value,
            'attendance_basis' => $activity->attendance->basis->value,
            'attendance_notice' => $activity->attendance->notice?->value,
            'attendees' => $activity->attendance->total,
            'attendees_members' => $activity->attendance->members,
            'attendees_non_members' => $activity->attendance->nonMembers,
            'attendees_no_data' => $activity->attendance->noData,
            'attendees_guests' => $activity->attendance->guests,
            'attendees_unidentified' => $activity->attendance->unidentified,
            'attendees_least_people' => $activity->attendance->leastPeople,
            'attendance_modules' => json_encode($activity->attendance->modules, JSON_THROW_ON_ERROR),
            'volunteers' => $activity->volunteers->count,
            'volunteers_partial' => $activity->volunteers->partial,
            'volunteers_own' => $activity->volunteers->own,
            'volunteers_guests' => $activity->volunteers->guests,
        ];
    }

    /**
     * Worked out from the sessions, so the ones without any go
     *
     * @param  list<CampaignFigures>  $campaigns
     */
    private function storeCampaigns(string $reportId, array $campaigns): void
    {
        ActivityReportCampaignModel::query()->where('report_id', $reportId)->delete();
        $now = $this->instant(Carbon::now());

        foreach (array_chunk($campaigns, self::ROWS_AT_ONCE) as $chunk) {
            ActivityReportCampaignModel::query()->insert(array_map(static fn (CampaignFigures $campaign): array => [
                'id' => Str::uuid7()->toString(),
                'report_id' => $reportId,
                'source' => $campaign->source,
                'campaign_id' => $campaign->campaignId,
                'title' => $campaign->title,
                'sessions' => $campaign->sessions,
                'sessions_in_events' => $campaign->sessionsInEvents,
                'players' => $campaign->players,
                'players_members' => $campaign->members,
                'players_non_members' => $campaign->nonMembers,
                'players_no_data' => $campaign->noData,
                'players_guest_attendances' => $campaign->guestAttendances,
                'players_unidentified_attendances' => $campaign->unidentifiedAttendances,
                'players_partial' => $campaign->partial,
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunk));
        }
    }

    private function storeDraft(string $reportId, GeneratedDraft $generated): void
    {
        $totals = $generated->draft->totals;
        $members = $generated->members;
        $notes = $generated->notes;

        ActivityReportDraftModel::query()->findOrNew($reportId)->forceFill([
            'report_id' => $reportId,
            'starts_on' => $generated->period->startsOn->format('Y-m-d'),
            'ends_on' => $generated->period->endsOn->format('Y-m-d'),
            'activities' => $totals->activities,
            'upcoming' => $totals->upcoming,
            'apart' => $totals->apart,
            'attendances' => $totals->attendances,
            'attendances_members' => $totals->members,
            'attendances_non_members' => $totals->nonMembers,
            'attendances_no_data' => $totals->noData,
            'attendances_guests' => $totals->guestAttendances,
            'without_attendance' => $totals->withoutAttendance,
            'people' => $totals->people,
            'volunteers' => $totals->volunteers,
            'volunteers_guests' => $totals->guestVolunteers,
            'without_volunteers' => $totals->withoutVolunteers,
            'is_partial' => $totals->partial,
            'is_mixed' => $totals->mixed,
            'membership_unreadable' => $notes->membershipUnreadable,
            'membership_approximate' => $notes->membershipApproximate,
            'membership_gaps' => array_column($notes->membershipGaps, 'value'),
            'members_unreadable' => $members->unreadable,
            'members_opening' => $members->opening,
            'members_joined' => $members->joined,
            'members_left' => $members->left,
            'members_closing' => $members->closing,
            'members_closing_day' => $members->closingDay,
            'members_by_age' => $members->byAge,
            'members_without_age' => $members->withoutAge,
            'members_source' => $members->source,
            'members_approximate' => $members->approximate,
            'members_gap' => $members->gap,
            'sources' => array_map(static fn (SourceAnswer $source): array => [
                'type' => $source->type,
                'label' => $source->label,
                'outcome' => $source->outcome->value,
                'read_at' => $source->readAt?->format(DATE_ATOM),
            ], $notes->sources),
            'unavailable_modules' => $notes->unavailableModules,
            'modules_unreadable' => $notes->modulesUnreadable,
            'inactive_modules' => $notes->inactiveModules,
            'uninstalled_modules' => $notes->uninstalledModules,
        ])->save();
    }

    private function toCampaign(ActivityReportCampaignModel $model): CampaignFigures
    {
        return new CampaignFigures(
            source: $model->source,
            campaignId: $model->campaign_id,
            title: $model->title,
            sessions: $model->sessions,
            sessionsInEvents: $model->sessions_in_events,
            players: $model->players,
            members: $model->players_members,
            nonMembers: $model->players_non_members,
            noData: $model->players_no_data,
            guestAttendances: $model->players_guest_attendances,
            unidentifiedAttendances: $model->players_unidentified_attendances,
            partial: $model->players_partial,
        );
    }

    /**
     * @return list<SourceAnswer>
     */
    private function sources(ActivityReportDraftModel $draft): array
    {
        return array_map(static fn (array $source): SourceAnswer => new SourceAnswer(
            $source['type'],
            $source['label'],
            SourceOutcome::from($source['outcome']),
            $source['read_at'] === null ? null : new DateTimeImmutable($source['read_at']),
        ), $draft->sources);
    }

    private function toMembers(ActivityReportDraftModel $draft): MemberFigures
    {
        return new MemberFigures(
            opening: $draft->members_opening,
            joined: $draft->members_joined,
            left: $draft->members_left,
            closing: $draft->members_closing,
            closingDay: $draft->members_closing_day?->format('Y-m-d'),
            byAge: $draft->members_by_age,
            withoutAge: $draft->members_without_age,
            source: $draft->members_source,
            approximate: $draft->members_approximate,
            gap: $draft->members_gap,
            unreadable: $draft->members_unreadable,
        );
    }

    /**
     * An upsert goes past the casts of the model, which write instants in the storage zone
     */
    private function instant(DateTimeInterface $instant): string
    {
        return DateTimeImmutable::createFromInterface($instant)->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }
}
