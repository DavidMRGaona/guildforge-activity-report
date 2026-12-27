<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Persistence\Eloquent;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Collection;
use Modules\ActivityReport\Domain\Draft\ActivityFacts;
use Modules\ActivityReport\Domain\Draft\ActivityKey;
use Modules\ActivityReport\Domain\Draft\AttendanceFigures;
use Modules\ActivityReport\Domain\Draft\ReportActivity;
use Modules\ActivityReport\Domain\Draft\VolunteerFigures;
use Modules\ActivityReport\Domain\Review\AttendanceCorrection;
use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\Contribution;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportReviewModel;

/**
 * Between the rows of the activities of a report and the domain
 */
final class ActivityRows
{
    /**
     * With their reviews, in the order they started. The reviews are read first: whoever writes from what is
     * read here carries their version, so if somebody writes between one query and the other the version is
     * the old one and nothing is saved over it.
     *
     * @return Collection<int, ActivityReportActivityModel>
     */
    public static function of(string $reportId): Collection
    {
        $reviews = ActivityReportReviewModel::query()
            ->whereIn('activity_id', ActivityReportActivityModel::query()->where('report_id', $reportId)->select('id'))
            ->get()
            ->keyBy('activity_id');

        return ActivityReportActivityModel::query()->where('report_id', $reportId)->orderBy('starts_at')->orderBy('id')->get()
            ->each(static fn (ActivityReportActivityModel $row): ActivityReportActivityModel => $row->setRelation('review', $reviews->get($row->id)));
    }

    /**
     * @param  Collection<int, ActivityReportActivityModel>  $rows
     * @return list<ReportActivity>
     */
    public static function activities(Collection $rows): array
    {
        $byId = $rows->keyBy('id');

        return array_values($rows->map(static function (ActivityReportActivityModel $row) use ($byId): ReportActivity {
            $parent = $row->parent_id === null ? null : $byId->get($row->parent_id);

            return new ReportActivity(
                facts: new ActivityFacts(
                    key: self::key($row),
                    kind: $row->kind,
                    title: $row->title,
                    startsAt: $row->starts_at->toDateTimeImmutable(),
                    endsAt: $row->ends_at?->toDateTimeImmutable(),
                    place: $row->place,
                    eventId: $row->event_id,
                    campaignId: $row->campaign_id,
                    campaignTitle: $row->campaign_title,
                    gameSystemId: $row->game_system_id,
                    gameSystemName: $row->game_system_name,
                    memberCents: $row->member_price_cents,
                    nonMemberCents: $row->non_member_price_cents,
                    access: $row->access,
                ),
                state: $row->state,
                attendance: AttendanceFigures::restore(
                    $row->attendance_basis,
                    $row->attendees,
                    $row->attendees_members,
                    $row->attendees_non_members,
                    $row->attendees_no_data,
                    $row->attendees_guests,
                    $row->attendees_unidentified,
                    $row->attendees_least_people,
                    $row->attendance_notice,
                    $row->attendance_modules,
                ),
                volunteers: new VolunteerFigures($row->volunteers, $row->volunteers_partial, $row->volunteers_own, $row->volunteers_guests),
                parent: $parent instanceof ActivityReportActivityModel ? self::key($parent) : null,
                isReplaced: $row->is_replaced,
                hasEscaped: $row->has_escaped,
                wasCounted: $row->was_counted,
                isToldGone: $row->is_told_gone,
            );
        })->all());
    }

    /**
     * @param  Collection<int, ActivityReportActivityModel>  $rows
     * @return array<string, BoardReview> by key, only the ones the board says something of
     */
    public static function reviews(Collection $rows): array
    {
        $reviews = [];
        foreach ($rows as $row) {
            if ($row->review instanceof ActivityReportReviewModel) {
                $reviews[self::key($row)->value()] = self::review($row->review);
            }
        }

        return $reviews;
    }

    /**
     * What each added to the different people the last time, by key and edition
     *
     * @param  Collection<int, ActivityReportActivityModel>  $rows
     * @return array<string, array<string, Contribution>>
     */
    public static function counted(Collection $rows): array
    {
        $counted = [];
        foreach ($rows as $row) {
            foreach (Edition::cases() as $edition) {
                $counted[self::key($row)->value()][$edition->value] = Contribution::fromArray($row->counted[$edition->value] ?? []);
            }
        }

        return $counted;
    }

    public static function key(ActivityReportActivityModel $row): ActivityKey
    {
        return new ActivityKey($row->source, $row->source_id);
    }

    /**
     * The columns of an activity but the one it is shown within, which needs the others
     *
     * @return array<string, bool|int|string|null>
     */
    public static function columns(ReportActivity $activity): array
    {
        $facts = $activity->facts;

        return [
            'state' => $activity->state->value,
            'kind' => $facts->kind->value,
            'title' => $facts->title,
            'starts_at' => self::instant($facts->startsAt),
            'ends_at' => $facts->endsAt instanceof DateTimeImmutable ? self::instant($facts->endsAt) : null,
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
            'was_counted' => $activity->wasCounted,
            'is_told_gone' => $activity->isToldGone,
            'is_replaced' => $activity->isReplaced,
            'has_escaped' => $activity->hasEscaped,
        ];
    }

    /**
     * @param  array<string, Contribution>  $counted  by edition
     */
    public static function countedColumn(array $counted): string
    {
        return json_encode((object) array_filter(array_map(static fn (Contribution $contribution): array => $contribution->toArray(), $counted)), JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    public static function reviewColumns(BoardReview $review): array
    {
        $corrections = $review->corrections;

        return [
            'title' => $corrections->title,
            'place' => $corrections->place,
            'description' => $corrections->description,
            'access' => $corrections->access,
            'member_price_cents' => $corrections->memberCents,
            'non_member_price_cents' => $corrections->nonMemberCents,
            'attendees' => $corrections->attendance?->total,
            'attendees_members' => $corrections->attendance?->members,
            'attendees_non_members' => $corrections->attendance?->nonMembers,
            'attendees_no_data' => $corrections->attendance?->noData,
            'volunteers' => $corrections->volunteers,
            'is_hidden' => $review->isHidden,
            'in_external' => $review->inExternal,
            'in_members' => $review->inMembers,
            'is_kept' => $review->isKept,
            'seen' => $review->seen,
            'placement' => $review->placement,
            'revision' => $review->revision,
        ];
    }

    /**
     * An upsert goes past the casts of the model, which write instants in the storage zone
     */
    public static function instant(DateTimeInterface $instant): string
    {
        return DateTimeImmutable::createFromInterface($instant)->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }

    private static function review(ActivityReportReviewModel $review): BoardReview
    {
        return new BoardReview(
            corrections: new Corrections(
                title: $review->title,
                place: $review->place,
                description: $review->description,
                attendance: AttendanceCorrection::written($review->attendees, $review->attendees_members, $review->attendees_non_members, $review->attendees_no_data),
                volunteers: $review->volunteers,
                access: $review->access,
                memberCents: $review->member_price_cents,
                nonMemberCents: $review->non_member_price_cents,
            ),
            isHidden: $review->is_hidden,
            inExternal: $review->in_external,
            inMembers: $review->in_members,
            isKept: $review->is_kept,
            seen: $review->seen,
            placement: $review->placement,
            revision: $review->revision,
        );
    }
}
