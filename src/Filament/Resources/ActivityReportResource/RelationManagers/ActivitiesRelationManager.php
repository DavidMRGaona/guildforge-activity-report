<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Resources\ActivityReportResource\RelationManagers;

use App\Filament\Actions\RowDetailsAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Grouping\Group as TableGroup;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Support\ActivitySection;
use Modules\ActivityReport\Filament\Support\ActivityTexts;
use Modules\ActivityReport\Filament\Support\DraftTexts;
use Modules\ActivityReport\Filament\Support\ReportOverview;
use Modules\ActivityReport\Filament\Support\UnknownLast;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportCampaignModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

/**
 * The activities of a report by section, only to be read. The ones within another are in a section of
 * their own, and so are the ones that no longer count, each with the reason.
 */
final class ActivitiesRelationManager extends RelationManager
{
    protected static string $relationship = 'activities';

    protected static bool $isLazy = false;

    /** @var array<string, ActivityReportCampaignModel>|null by source and campaign */
    private ?array $campaigns = null;

    /** @var array<string, int>|null */
    private ?array $counts = null;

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

    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $tabs = [];

        foreach (ActivitySection::cases() as $section) {
            $count = $this->counts()[$section->value] ?? 0;

            if ($count === 0 && ! $section->showsEmpty()) {
                continue;
            }

            $tabs[$section->value] = Tab::make($section->label())
                ->badge(DraftTexts::number($count))
                ->modifyQueryUsing(static fn (Builder $query): Builder => $section->only($query));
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
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with(['within:id,parent_id,kind,title', 'parent:id,title']))
            ->columns([
                TextColumn::make('title')
                    ->label(DraftTexts::text('activities.columns.title'))
                    ->description($this->description(...))
                    ->searchable()
                    ->wrap(),

                TextColumn::make('starts_at')
                    ->label(DraftTexts::text('activities.columns.starts_at'))
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->visibleFrom('md'),

                $this->figure('attendees', 'attendees'),
                $this->figure('attendees_members', 'members')->visibleFrom('xl'),
                $this->figure('attendees_non_members', 'non_members')->visibleFrom('xl'),
                $this->figure('attendees_no_data', 'no_data')->visibleFrom('2xl'),
                $this->figure('volunteers', 'volunteers')
                    ->formatStateUsing(static fn (?int $state, ActivityReportActivityModel $record): string => $record->volunteers_partial ? DraftTexts::atLeast($state) : DraftTexts::number($state))
                    ->visibleFrom('xl'),
            ])
            ->recordActions([RowDetailsAction::makeIconButton()])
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

    /**
     * @param  literal-string  $column
     */
    private function figure(string $column, string $label): TextColumn
    {
        return TextColumn::make($column)
            ->label(DraftTexts::text('activities.columns.'.$label))
            ->formatStateUsing(static fn (?int $state): string => DraftTexts::number($state))
            ->placeholder(DraftTexts::text('numbers.unknown'))
            ->alignCenter()
            ->sortable(query: UnknownLast::sort($column));
    }

    private function description(ActivityReportActivityModel $record): ?HtmlString
    {
        $lines = [
            ...array_map(static fn (string $line): string => '<span class="block">'.e($line).'</span>', array_filter([ActivityTexts::facts($record), ActivityTexts::includes($record)])),
            // The colours of the panel theme, light and dark, which compiles no class of a module
            ...array_map(static fn (string $line): string => '<span class="block" style="color: light-dark(var(--warning-700), var(--warning-400))">'.e($line).'</span>', ActivityTexts::notices($record)),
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
                $campaign = $this->campaigns()[$record->source.' '.$record->campaign_id] ?? null;

                return $campaign instanceof ActivityReportCampaignModel ? self::wrapped($this->describe($campaign)) : null;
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
            ->getTitleFromRecordUsing(static fn (ActivityReportActivityModel $record): HtmlString => self::wrapped($record->parent->title ?? ''));
    }

    /**
     * Filament keeps the heading of a group on one line, which widens the table on a phone
     */
    private static function wrapped(string $text): HtmlString
    {
        return new HtmlString('<span style="white-space: normal">'.e($text).'</span>');
    }

    /**
     * «12 sesiones, 2 de ellas dentro de un evento · 5 jugadores (con cuenta: 4 socios, 1 no socio)»
     */
    private function describe(ActivityReportCampaignModel $campaign): string
    {
        $sessions = DraftTexts::choice('activities.sessions', $campaign->sessions);

        if ($campaign->sessions_in_events > 0) {
            $sessions .= ', '.DraftTexts::choice('activities.sessions_in_events', $campaign->sessions_in_events);
        }

        if ($campaign->players === null) {
            return $sessions;
        }

        $players = $campaign->players_partial && $campaign->players > 0
            ? DraftTexts::text('activities.players_at_least', ['count' => DraftTexts::number($campaign->players)])
            : DraftTexts::choice('activities.players', $campaign->players);
        $split = DraftTexts::text('activities.players_split', [
            'members' => DraftTexts::number($campaign->players_members),
            'non_members' => DraftTexts::number($campaign->players_non_members),
        ]);

        if ((int) $campaign->players_no_data > 0) {
            $split .= ', '.DraftTexts::text('activities.players_no_data', ['count' => DraftTexts::number($campaign->players_no_data)]);
        }

        $withoutAccount = [];
        foreach (['players_guests' => $campaign->players_guest_attendances, 'players_unidentified' => $campaign->players_unidentified_attendances] as $text => $times) {
            if ((int) $times > 0) {
                $withoutAccount[] = DraftTexts::choice('activities.'.$text, (int) $times);
            }
        }

        return implode(' · ', [$sessions, "{$players} ({$split})", ...$withoutAccount]);
    }

    /**
     * @return array<string, ActivityReportCampaignModel>
     */
    private function campaigns(): array
    {
        return $this->campaigns ??= $this->report()->campaigns()->get()
            ->keyBy(static fn (ActivityReportCampaignModel $campaign): string => $campaign->source.' '.$campaign->campaign_id)
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        return $this->counts ??= $this->report()->activities()->get(['id', 'state', 'parent_id', 'kind'])
            ->countBy(static fn (ActivityReportActivityModel $activity): string => ActivitySection::of($activity)->value)
            ->all();
    }

    private function report(): ActivityReportModel
    {
        $report = $this->getOwnerRecord();
        assert($report instanceof ActivityReportModel);

        return $report;
    }
}
