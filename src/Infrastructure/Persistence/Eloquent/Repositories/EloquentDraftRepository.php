<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories;

use App\Domain\Authorization\Enums\MemberHistoryGap;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\ActivityReport\Domain\Draft\ActivityKey;
use Modules\ActivityReport\Domain\Draft\CampaignFigures;
use Modules\ActivityReport\Domain\Draft\Draft;
use Modules\ActivityReport\Domain\Draft\EarlierDraft;
use Modules\ActivityReport\Domain\Draft\GeneratedDraft;
use Modules\ActivityReport\Domain\Draft\GeneratedNotes;
use Modules\ActivityReport\Domain\Draft\MemberFigures;
use Modules\ActivityReport\Domain\Draft\ReadingNotes;
use Modules\ActivityReport\Domain\Draft\ReportActivity;
use Modules\ActivityReport\Domain\Draft\SourceAnswer;
use Modules\ActivityReport\Domain\Draft\SourceOutcome;
use Modules\ActivityReport\Domain\Repositories\DraftRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\ReviewRepositoryInterface;
use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\Contribution;
use Modules\ActivityReport\Domain\Review\DistinctFigures;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Domain\Review\ReviewedDraft;
use Modules\ActivityReport\Domain\Review\ReviewedReport;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\ActivityRows;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportCampaignModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportDraftModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportReviewModel;

/**
 * What a generation leaves and what the board says over it, in tables of their own. The first is written
 * in batches, so the queries do not grow with each activity.
 */
final readonly class EloquentDraftRepository implements DraftRepositoryInterface, ReviewRepositoryInterface
{
    private const int ROWS_AT_ONCE = 200;

    public function earlier(string $reportId): EarlierDraft
    {
        $draft = ActivityReportDraftModel::query()->find($reportId);
        $rows = ActivityRows::of($reportId);

        return new EarlierDraft(
            activities: ActivityRows::activities($rows),
            campaigns: $this->campaigns($reportId),
            sources: $draft instanceof ActivityReportDraftModel ? $this->sources($draft) : [],
            members: $draft instanceof ActivityReportDraftModel ? $this->toMembers($draft) : null,
            period: $draft instanceof ActivityReportDraftModel ? ReportPeriod::between($draft->starts_on, $draft->ends_on) : null,
            reviews: ActivityRows::reviews($rows),
            counted: ActivityRows::counted($rows),
            internalLife: $draft?->internalLife(),
        );
    }

    public function notes(string $reportId): ?GeneratedNotes
    {
        $draft = ActivityReportDraftModel::query()->find($reportId);

        return $draft instanceof ActivityReportDraftModel ? new GeneratedNotes($this->toMembers($draft), new ReadingNotes(
            sources: $this->sources($draft),
            unavailableModules: $draft->unavailable_modules,
            modulesUnreadable: $draft->modules_unreadable,
            inactiveModules: $draft->inactive_modules,
            uninstalledModules: $draft->uninstalled_modules,
            membershipUnreadable: $draft->membership_unreadable,
            membershipApproximate: $draft->membership_approximate,
            membershipGaps: array_values(array_filter(array_map(MemberHistoryGap::tryFrom(...), $draft->membership_gaps))),
        ), $draft->internalLife()) : null;
    }

    public function report(string $reportId): ReviewedReport
    {
        // First, for the same reason as the reviews (ActivityRows::of)
        $generatedAt = ActivityReportModel::query()->find($reportId)?->generated_at?->toDateTimeImmutable();
        $draft = ActivityReportDraftModel::query()->find($reportId);
        $rows = ActivityRows::of($reportId);

        return new ReviewedReport(
            ReviewedDraft::of(ActivityRows::activities($rows), ActivityRows::reviews($rows), ActivityRows::counted($rows)),
            $rows->mapWithKeys(static fn (ActivityReportActivityModel $row): array => [$row->id => ActivityRows::key($row)->value()])->all(),
            $draft instanceof ActivityReportDraftModel ? $this->distinct($draft) : [],
            $this->campaigns($reportId),
            $generatedAt,
            $draft instanceof ActivityReportDraftModel ? ReportPeriod::between($draft->starts_on, $draft->ends_on) : null,
        );
    }

    public function saveReview(string $activityId, BoardReview $review): void
    {
        $this->writeReview($activityId, $review);

        // The board has it in front: nothing more to be told of where it came from
        ActivityReportActivityModel::query()->whereKey($activityId)->toBase()->update(['has_escaped' => false]);
    }

    public function saveByHand(string $reportId, string $activityId, ReportActivity $activity): void
    {
        $now = ActivityRows::instant(Carbon::now());
        $columns = [...ActivityRows::columns($activity), 'updated_at' => $now];

        ActivityReportActivityModel::query()->upsert([[
            'id' => $activityId,
            'report_id' => $reportId,
            'source' => $activity->facts->key->source,
            'source_id' => $activity->facts->key->id,
            ...$columns,
            'created_at' => $now,
        ]], ['id'], array_keys($columns));
    }

    public function arrange(string $reportId, ReviewedReport $report): void
    {
        $rows = ActivityReportActivityModel::query()->where('report_id', $reportId)->get(['id', 'source', 'source_id', 'parent_id']);
        $ids = $rows->mapWithKeys(static fn (ActivityReportActivityModel $row): array => [ActivityRows::key($row)->value() => $row->id])->all();

        foreach ($rows as $row) {
            $parent = $ids[$report->activity($row->id)?->parent?->value() ?? ''] ?? null;

            if ($parent !== $row->parent_id) {
                ActivityReportActivityModel::query()->whereKey($row->id)->update(['parent_id' => $parent]);
            }
        }
    }

    public function deleteByHand(string $reportId, string $activityId): void
    {
        $row = ActivityReportActivityModel::query()->where('report_id', $reportId)->where('source', ActivityKey::BY_HAND)->find($activityId);
        $draft = ActivityReportDraftModel::query()->find($reportId);

        if ($row instanceof ActivityReportActivityModel && $draft instanceof ActivityReportDraftModel) {
            foreach ($this->distinct($draft) as $edition => $figures) {
                $left = $figures->without(Contribution::fromArray($row->counted[$edition] ?? []));
                $draft->forceFill([
                    'people_'.$edition => $left->people,
                    'volunteers_'.$edition => $left->volunteers,
                    'is_outdated_'.$edition => $left->outdated,
                ]);
            }

            $draft->save();
        }

        $row?->delete();
    }

    public function deleteGone(string $reportId, ReviewedReport $report): void
    {
        $gone = $report->idsWhere(static fn (ReviewedActivity $activity): bool => $activity->goesOnClosing());

        if ($gone === []) {
            return;
        }

        foreach ($report->inherited() as $id => $review) {
            $this->writeReview($id, $review);
        }

        foreach (array_chunk($gone, self::ROWS_AT_ONCE) as $some) {
            ActivityReportActivityModel::query()->where('report_id', $reportId)->whereKey($some)->delete();
        }

        // The players of one that nobody shows any more, whose name would stay behind
        ActivityReportCampaignModel::query()
            ->where('report_id', $reportId)
            ->whereNotExists(static fn (Builder $sessions): Builder => $sessions
                ->selectRaw('1')
                ->from('activity_report_activities')
                ->whereColumn('activity_report_activities.report_id', 'activity_report_campaigns.report_id')
                ->whereColumn('activity_report_activities.source', 'activity_report_campaigns.source')
                ->whereColumn('activity_report_activities.campaign_id', 'activity_report_campaigns.campaign_id'))
            ->delete();
    }

    private function writeReview(string $activityId, BoardReview $review): void
    {
        ActivityReportReviewModel::query()->findOrNew($activityId)->forceFill([
            'activity_id' => $activityId,
            ...ActivityRows::reviewColumns($review),
        ])->save();
    }

    /**
     * @return array<string, DistinctFigures> by edition
     */
    private function distinct(ActivityReportDraftModel $draft): array
    {
        return [
            Edition::External->value => new DistinctFigures($draft->people_external, $draft->volunteers_external, $draft->is_partial_external, $draft->is_outdated_external),
            Edition::Members->value => new DistinctFigures($draft->people_members, $draft->volunteers_members, $draft->is_partial_members, $draft->is_outdated_members),
        ];
    }

    public function store(string $reportId, GeneratedDraft $generated): void
    {
        $this->storeActivities($reportId, $generated->draft);
        $this->storeCampaigns($reportId, $generated->draft->campaigns);
        $this->storeDraft($reportId, $generated);
    }

    /**
     * On the row each activity already has. The ones that hold others go first, so the ones within
     * them find their row. Of the ones the board added only whether the period leaves them out is
     * written, and what they add to the different people.
     */
    private function storeActivities(string $reportId, Draft $draft): void
    {
        $ids = [];
        foreach (ActivityReportActivityModel::query()->where('report_id', $reportId)->get(['id', 'source', 'source_id']) as $stored) {
            $ids[ActivityRows::key($stored)->value()] = $stored->id;
        }

        foreach ($draft->activities as $activity) {
            $ids[$activity->facts->key->value()] ??= Str::uuid7()->toString();
        }

        $now = ActivityRows::instant(Carbon::now());
        $ofTheWeb = array_filter($draft->activities, static fn (ReportActivity $activity): bool => ! $activity->facts->key->isByHand());
        $holding = array_filter($ofTheWeb, static fn (ReportActivity $activity): bool => ! $activity->parent instanceof ActivityKey);
        $within = array_filter($ofTheWeb, static fn (ReportActivity $activity): bool => $activity->parent instanceof ActivityKey);

        foreach ([$holding, $within] as $group) {
            foreach (array_chunk($group, self::ROWS_AT_ONCE) as $chunk) {
                $rows = array_map(static fn (ReportActivity $activity): array => [
                    'id' => $ids[$activity->facts->key->value()],
                    'report_id' => $reportId,
                    'source' => $activity->facts->key->source,
                    'source_id' => $activity->facts->key->id,
                    ...ActivityRows::columns($activity),
                    'parent_id' => $activity->parent instanceof ActivityKey ? $ids[$activity->parent->value()] : null,
                    'counted' => ActivityRows::countedColumn($draft->counted[$activity->facts->key->value()] ?? []),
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

        foreach ($draft->activities as $activity) {
            if ($activity->facts->key->isByHand()) {
                // Not even its date of change
                ActivityReportActivityModel::query()->whereKey($ids[$activity->facts->key->value()])->toBase()->update([
                    'state' => $activity->state->value,
                    'counted' => ActivityRows::countedColumn($draft->counted[$activity->facts->key->value()] ?? []),
                    'was_counted' => $activity->wasCounted,
                ]);
            }
        }

        // The only thing of a review a generation writes, and it is not what the board says
        foreach ($draft->forgotten as $key => $review) {
            ActivityReportReviewModel::query()->whereKey($ids[$key])->toBase()->update(['seen' => json_encode($review->seen, JSON_THROW_ON_ERROR)]);
        }
    }

    /**
     * Worked out from the sessions, so the ones without any go
     *
     * @param  list<CampaignFigures>  $campaigns
     */
    private function storeCampaigns(string $reportId, array $campaigns): void
    {
        ActivityReportCampaignModel::query()->where('report_id', $reportId)->delete();
        $now = ActivityRows::instant(Carbon::now());

        foreach (array_chunk($campaigns, self::ROWS_AT_ONCE) as $chunk) {
            ActivityReportCampaignModel::query()->insert(array_map(static fn (CampaignFigures $campaign): array => [
                'id' => Str::uuid7()->toString(),
                'report_id' => $reportId,
                'edition' => $campaign->edition->value,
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
        $external = $generated->draft->distinct[Edition::External->value];
        $forMembers = $generated->draft->distinct[Edition::Members->value];
        $members = $generated->members;
        $notes = $generated->notes;

        ActivityReportDraftModel::query()->findOrNew($reportId)->forceFill([
            'report_id' => $reportId,
            'starts_on' => $generated->period->startsOn->format('Y-m-d'),
            'ends_on' => $generated->period->endsOn->format('Y-m-d'),
            'upcoming' => $generated->draft->upcoming,
            'people_external' => $external->people,
            'volunteers_external' => $external->volunteers,
            'is_partial_external' => $external->partial,
            'is_outdated_external' => $external->outdated,
            'people_members' => $forMembers->people,
            'volunteers_members' => $forMembers->volunteers,
            'is_partial_members' => $forMembers->partial,
            'is_outdated_members' => $forMembers->outdated,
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
            'internal_life' => $generated->internalLife->toArray(),
        ])->save();
    }

    /**
     * @return list<CampaignFigures>
     */
    private function campaigns(string $reportId): array
    {
        return array_values(ActivityReportCampaignModel::query()->where('report_id', $reportId)->orderBy('id')->get()->map($this->toCampaign(...))->all());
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
            edition: $model->edition,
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
}
