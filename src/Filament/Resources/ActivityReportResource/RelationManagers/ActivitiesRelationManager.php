<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Resources\ActivityReportResource\RelationManagers;

use App\Filament\Actions\RowDetailsAction;
use Closure;
use Filament\Actions\ActionGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group as TableGroup;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Modules\ActivityReport\Application\Services\ActivityReviewServiceInterface;
use Modules\ActivityReport\Domain\Draft\ActivityKey;
use Modules\ActivityReport\Domain\Draft\CampaignFigures;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Domain\Review\ReviewedReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Support\ActivitySection;
use Modules\ActivityReport\Filament\Support\ActivityTexts;
use Modules\ActivityReport\Filament\Support\DraftTexts;
use Modules\ActivityReport\Filament\Support\ReportOverview;
use Modules\ActivityReport\Filament\Support\ReviewActions;
use Modules\ActivityReport\Filament\Support\ReviewFilter;
use Modules\ActivityReport\Filament\Support\UnknownLast;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

/**
 * The activities of a report by section, with what the board says of each over what the web gives. The
 * ones within another are in a section of their own, and so are the ones that do not count, each with the
 * reason. The hidden ones are only in the last, with all the others, where the filter looks.
 */
final class ActivitiesRelationManager extends RelationManager
{
    protected static string $relationship = 'activities';

    protected static bool $isLazy = false;

    /** What the page listens to, to read again the figures of the report */
    public const string REVIEWED = 'activity-report-reviewed';

    private const string FILTER = 'review';

    /** As it stands in this request */
    private ?ReviewedReport $reviewed = null;

    /** @var array<string, list<CampaignFigures>> by edition, as they stand in this request */
    private array $campaigns = [];

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return DraftTexts::text('activities.title');
    }

    /**
     * Whoever sees the reports sees what they hold. Before the first generation there is nothing.
     */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return ActivityReportResource::canViewAny() && $ownerRecord instanceof ActivityReportModel && $ownerRecord->generated_at !== null;
    }

    /**
     * The section that was open may be gone once the report is generated again: Filament would then show
     * every activity mixed. It goes back to the first one, before the table is built for it.
     */
    public function bootedInteractsWithTable(): void
    {
        $isGone = $this->leaveMissingSection();

        parent::bootedInteractsWithTable();

        if ($isGone) {
            $this->resetPage();
        }
    }

    #[Unexposed]
    public function updatedActiveTab(): void
    {
        $this->leaveMissingSection();

        parent::updatedActiveTab();
    }

    /**
     * What is filtered is looked for among all of them, whatever section was open
     */
    #[Unexposed]
    public function updatedTableFilters(): void
    {
        if ($this->filter() instanceof ReviewFilter && $this->activeTab !== ActivitySection::All->value) {
            $this->activeTab = ActivitySection::All->value;
            $this->updatedActiveTab();
        }

        parent::updatedTableFilters();
    }

    /**
     * Filament's own actions are never offered: the ones of the board are ReviewActions
     */
    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * Whether the board may write about its activities now; the service asks again
     */
    #[Unexposed]
    public function isReviewable(): bool
    {
        return ActivityReportResource::canEdit($this->report());
    }

    #[Unexposed]
    public function reportId(): string
    {
        return $this->report()->id;
    }

    /**
     * As it stands with what the board says; null when somebody deleted it meanwhile
     */
    #[Unexposed]
    public function activity(ActivityReportActivityModel $row): ?ReviewedActivity
    {
        return $this->reviewed()->activity($row->id);
    }

    /**
     * Somebody wrote about an activity: everything is read again, here and in the rest of the page
     */
    #[Unexposed]
    public function reviewChanged(): void
    {
        $this->reviewed = null;
        $this->campaigns = [];
        $this->flushCachedTableRecords();
        $this->dispatch(self::REVIEWED);
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $tabs = [];

        foreach (ActivitySection::cases() as $section) {
            $count = count($this->reviewed()->idsWhere($section->holds(...)));

            if ($count === 0 && ! $section->showsEmpty()) {
                continue;
            }

            $tabs[$section->value] = Tab::make($section->label())
                ->badge(DraftTexts::number($count))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereKey($this->reviewed()->idsWhere($section->holds(...))));
        }

        return $tabs;
    }

    /**
     * On a phone the sections go on several lines: Filament would scroll them sideways, and the last
     * ones, where the board finds what does not count, would be out of sight. It takes no class nor
     * style for that element, and the panel theme compiles none of a module.
     */
    public function getTabsContentComponent(): Component
    {
        return Group::make([
            Html::make(new HtmlString('<style>.activity-report-sections .fi-tabs { flex-wrap: wrap; row-gap: 0.25rem; justify-content: center }</style>')),
            parent::getTabsContentComponent(),
        ])->gap(false)->extraAttributes(['class' => 'activity-report-sections']);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(null)
            ->columns([
                TextColumn::make('title')
                    ->label(DraftTexts::text('activities.columns.title'))
                    ->state(fn (ActivityReportActivityModel $record): string => $this->activity($record)->facts->title ?? $record->title)
                    ->description($this->description(...))
                    ->searchable(query: $this->search(...))
                    ->wrap(),
                TextColumn::make('starts_at')
                    ->label(DraftTexts::text('activities.columns.starts_at'))
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->visibleFrom('md'),
                $this->figure('attendees', 'attendees', static fn (ReviewedActivity $activity): ?int => $activity->attendance->total),
                $this->figure('attendees_members', 'members', static fn (ReviewedActivity $activity): ?int => $activity->attendance->isSplitUnknown() ? null : $activity->attendance->members)->visibleFrom('xl'),
                $this->figure('attendees_non_members', 'non_members', static fn (ReviewedActivity $activity): ?int => $activity->attendance->isSplitUnknown() ? null : $activity->attendance->nonMembers)->visibleFrom('xl'),
                $this->figure('attendees_no_data', 'no_data', static fn (ReviewedActivity $activity): ?int => $activity->attendance->noData)->visibleFrom('2xl'),
                $this->figure('volunteers', 'volunteers', static fn (ReviewedActivity $activity): ?int => $activity->volunteers->count)
                    ->formatStateUsing(fn (?int $state, ActivityReportActivityModel $record): string => $this->activity($record)?->volunteers->partial === true ? DraftTexts::atLeast($state) : DraftTexts::number($state))
                    ->visibleFrom('xl'),
            ])
            ->filters([
                SelectFilter::make(self::FILTER)
                    ->label(DraftTexts::text('activities.filters.label'))
                    ->options(ReviewFilter::options())
                    ->native(false)
                    ->query(function (Builder $query, array $data): Builder {
                        $filter = ReviewFilter::tryFrom(is_string($data['value'] ?? null) ? $data['value'] : '');

                        return $filter instanceof ReviewFilter ? $query->whereKey($this->reviewed()->idsWhere($filter->passes(...))) : $query;
                    }),
            ])
            ->headerActions([ReviewActions::add()])
            ->recordActions([ActionGroup::make([RowDetailsAction::make(), ...ReviewActions::ofRow()])])
            ->defaultSort('starts_at')
            // Without it the pages of a table with ties skip rows and repeat others
            ->defaultKeySort()
            ->defaultGroup(fn (): ?TableGroup => match ($this->activeTab) {
                ActivitySection::Campaigns->value => $this->byCampaign(),
                ActivitySection::Within->value => $this->byParent(),
                default => null,
            })
            ->groupingSettingsHidden()
            ->emptyStateHeading(DraftTexts::text('activities.empty'))
            ->poll(fn (): ?string => ReportOverview::pollingInterval($this->report()));
    }

    private function leaveMissingSection(): bool
    {
        if ($this->activeTab === null || array_key_exists($this->activeTab, $this->getCachedTabs())) {
            return false;
        }

        $this->activeTab = ActivitySection::Events->value;

        return true;
    }

    private function filter(): ?ReviewFilter
    {
        $value = $this->tableFilters[self::FILTER]['value'] ?? null;

        return ReviewFilter::tryFrom(is_string($value) ? $value : '');
    }

    /**
     * By the title it has now or the one of the web
     *
     * @param  Builder<ActivityReportActivityModel>  $query
     * @return Builder<ActivityReportActivityModel>
     */
    private function search(Builder $query, string $search): Builder
    {
        $like = "%{$search}%";

        return $query->where(static fn (Builder $titles): Builder => $titles
            ->whereLike('title', $like)
            ->orWhereHas('review', static fn (Builder $review): Builder => $review->whereLike('title', $like)));
    }

    /**
     * A figure as it stands, sorted by it: the one of the board goes over the one of the web
     *
     * @param  literal-string  $column
     * @param  Closure(ReviewedActivity): ?int  $figure
     */
    private function figure(string $column, string $label, Closure $figure): TextColumn
    {
        return TextColumn::make($column)
            ->label(DraftTexts::text('activities.columns.'.$label))
            ->state(function (ActivityReportActivityModel $record) use ($figure): ?int {
                $activity = $this->activity($record);

                return $activity instanceof ReviewedActivity ? $figure($activity) : null;
            })
            ->formatStateUsing(static fn (?int $state): string => DraftTexts::number($state))
            ->placeholder(DraftTexts::text('numbers.unknown'))
            ->alignCenter()
            ->sortable(query: fn (Builder $query, string $direction): Builder => $this->sortBy($query, $direction, $figure));
    }

    private function description(ActivityReportActivityModel $record): ?HtmlString
    {
        $activity = $this->activity($record);

        if (! $activity instanceof ReviewedActivity) {
            return null;
        }

        $facts = [ActivityTexts::facts($activity), ActivityTexts::includes($activity, $this->reviewed()->draft->within($activity->facts->key)), ...ActivityTexts::review($activity)];
        $lines = [
            ...array_map(static fn (string $line): string => '<span class="block">'.e($line).'</span>', array_filter($facts)),
            // The colours of the panel theme, light and dark, which compiles no class of a module
            ...array_map(static fn (string $line): string => '<span class="block" style="color: light-dark(var(--warning-700), var(--warning-400))">'.e($line).'</span>', ActivityTexts::notices($activity)),
        ];

        return $lines === [] ? null : new HtmlString(implode('', $lines));
    }

    private function byCampaign(): TableGroup
    {
        return TableGroup::make('campaign_id')
            ->titlePrefixedWithLabel(false)
            ->orderQueryUsing(static fn (Builder $query): Builder => $query->orderBy('campaign_title')->orderBy('campaign_id'))
            ->getTitleFromRecordUsing(static fn (ActivityReportActivityModel $record): HtmlString => self::wrapped($record->campaign_title ?? DraftTexts::text('activities.without_campaign')))
            ->getDescriptionFromRecordUsing(function (ActivityReportActivityModel $record): ?HtmlString {
                $campaign = $record->campaign_id === null ? null : $this->campaign($record->source, $record->campaign_id);

                return $campaign === null ? null : self::wrapped($campaign);
            });
    }

    /**
     * By the day of the one that holds them
     */
    private function byParent(): TableGroup
    {
        return TableGroup::make('parent_id')
            ->titlePrefixedWithLabel(false)
            ->orderQueryUsing(static fn (Builder $query): Builder => $query
                ->orderBy(
                    ActivityReportActivityModel::query()
                        ->from('activity_report_activities', 'holding')
                        ->select('holding.starts_at')
                        ->whereColumn('holding.id', 'activity_report_activities.parent_id'),
                )
                ->orderBy('activity_report_activities.parent_id'))
            ->getTitleFromRecordUsing(fn (ActivityReportActivityModel $record): HtmlString => self::wrapped($this->titleOfParent($record)));
    }

    /**
     * Filament keeps the heading of a group on one line, which widens the table on a phone
     */
    private static function wrapped(string $text): HtmlString
    {
        return new HtmlString('<span style="white-space: normal">'.e($text).'</span>');
    }

    private function titleOfParent(ActivityReportActivityModel $row): string
    {
        $parent = $this->activity($row)?->parent;

        return $parent instanceof ActivityKey ? $this->reviewed()->draft->activities[$parent->value()]->facts->title : '';
    }

    /**
     * What there is of a campaign: once when both editions say the same, and otherwise of each
     */
    private function campaign(string $source, string $campaignId): ?string
    {
        $texts = [];
        foreach (Edition::cases() as $edition) {
            $campaign = array_find($this->campaigns[$edition->value] ??= $this->reviewed()->campaigns($edition), static fn (CampaignFigures $campaign): bool => $campaign->source === $source && $campaign->campaignId === $campaignId);

            if ($campaign instanceof CampaignFigures) {
                $texts[$edition->value] = $this->describe($campaign);
            }
        }

        if (count($texts) === count(Edition::cases()) && count(array_unique($texts)) === 1) {
            return array_first($texts);
        }

        $ofEach = [];
        foreach ($texts as $edition => $text) {
            $ofEach[] = DraftTexts::text('activities.in_edition.'.$edition, ['text' => $text]);
        }

        return $ofEach === [] ? null : implode(' ', $ofEach);
    }

    /**
     * «12 sesiones, 2 de ellas dentro de un evento · 5 jugadores (con cuenta: 4 socios, 1 no socio)»
     */
    private function describe(CampaignFigures $campaign): string
    {
        $sessions = DraftTexts::choice('activities.sessions', $campaign->sessions);

        if ($campaign->sessionsInEvents > 0) {
            $sessions .= ', '.DraftTexts::choice('activities.sessions_in_events', $campaign->sessionsInEvents);
        }

        if ($campaign->players === null) {
            return $sessions;
        }

        $players = $campaign->partial && $campaign->players > 0
            ? DraftTexts::text('activities.players_at_least', ['count' => DraftTexts::number($campaign->players)])
            : DraftTexts::choice('activities.players', $campaign->players);

        // Only while they are the ones who were told apart
        if ($campaign->members !== null) {
            $split = DraftTexts::text('activities.players_split', [
                'members' => DraftTexts::number($campaign->members),
                'non_members' => DraftTexts::number($campaign->nonMembers),
            ]);

            if ((int) $campaign->noData > 0) {
                $split .= ', '.DraftTexts::text('activities.players_no_data', ['count' => DraftTexts::number($campaign->noData)]);
            }

            $players .= " ({$split})";
        }

        $withoutAccount = [];
        foreach (['players_guests' => $campaign->guestAttendances, 'players_unidentified' => $campaign->unidentifiedAttendances] as $text => $times) {
            if ((int) $times > 0) {
                $withoutAccount[] = DraftTexts::choice('activities.'.$text, (int) $times);
            }
        }

        return implode(' · ', [$sessions, $players, ...$withoutAccount]);
    }

    /**
     * @param  Builder<ActivityReportActivityModel>  $query
     * @param  Closure(ReviewedActivity): ?int  $figure
     * @return Builder<ActivityReportActivityModel>
     */
    private function sortBy(Builder $query, string $direction, Closure $figure): Builder
    {
        $figures = [];
        foreach ($this->reviewed()->idsWhere(static fn (): bool => true) as $id) {
            $activity = $this->reviewed()->activity($id);
            $figures[$id] = $activity instanceof ReviewedActivity ? $figure($activity) : null;
        }

        return UnknownLast::sortFigures($query, $figures, 'activity_report_activities.id', $direction);
    }

    private function reviewed(): ReviewedReport
    {
        return $this->reviewed ??= resolve(ActivityReviewServiceInterface::class)->report($this->report()->id);
    }

    private function report(): ActivityReportModel
    {
        $report = $this->getOwnerRecord();
        assert($report instanceof ActivityReportModel);

        return $report;
    }
}
