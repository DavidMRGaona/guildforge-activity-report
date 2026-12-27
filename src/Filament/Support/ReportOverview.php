<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use Closure;
use DateTimeImmutable;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\TextSize;
use Illuminate\Support\HtmlString;
use Modules\ActivityReport\Application\Services\ActivityReviewServiceInterface;
use Modules\ActivityReport\Application\Services\ReportTextsServiceInterface;
use Modules\ActivityReport\Domain\Closing\ClosingBlocker;
use Modules\ActivityReport\Domain\Draft\InternalLife;
use Modules\ActivityReport\Domain\Draft\InternalSource;
use Modules\ActivityReport\Domain\Draft\SourceOutcome;
use Modules\ActivityReport\Domain\Enums\GenerationProblem;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\EditionTotals;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Domain\Review\ReviewedReport;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportDraftModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

/**
 * What a report says as a whole, only to be read: how its generation goes, its totals, the members of
 * the association and everything the web could not answer. Built for the record as it is on each
 * request, so while it is being generated the page asks again on its own until it ends.
 */
final readonly class ReportOverview
{
    private const string POLL = '4s';

    private function __construct(
        private ActivityReportModel $report,
        private ?ActivityReportDraftModel $draft,
        private ReviewedReport $reviewed,
        private BoardTexts $texts,
    ) {}

    /**
     * @return list<Component>
     */
    public static function of(ActivityReportModel $report): array
    {
        $overview = new self($report, $report->draft()->first(), resolve(ActivityReviewServiceInterface::class)->report($report->id), resolve(ReportTextsServiceInterface::class)->of($report->id));

        return [
            // Together, so what only a screen reader finds leaves no gap
            Group::make([
                $overview->announcement(),
                Group::make([
                    ...$overview->status(),
                    ...$overview->draft instanceof ActivityReportDraftModel ? [
                        ...$overview->review(),
                        ...$overview->summaries($overview->draft),
                        $overview->members($overview->draft),
                        ...$overview->internalLife($overview->draft->internalLife()),
                        ...$overview->notices($overview->draft),
                    ] : [],
                    $overview->texts(),
                ])->gap(),
            ])->gap(false),
        ];
    }

    /**
     * How often the page asks again; null once there is nothing to wait for
     */
    public static function pollingInterval(ActivityReportModel $report): ?string
    {
        return $report->isBeingGenerated() ? self::POLL : null;
    }

    /**
     * @return list<Component>
     */
    private function status(): array
    {
        $callouts = [];
        $problem = $this->problem();

        if ($this->isFinal()) {
            $callouts[] = Callout::make(DraftTexts::text('status.closed'))
                ->description(implode(' ', array_filter([
                    $this->report->closed_at === null ? null : DraftTexts::text('status.closed_at', ['date' => DraftTexts::moment($this->report->closed_at)]),
                    DraftTexts::text('status.closed_help'),
                ])))
                ->icon('heroicon-o-lock-closed')
                ->info();
        }

        if ($this->report->isBeingGenerated()) {
            $callouts[] = Callout::make(DraftTexts::text('status.generating'))
                ->description(DraftTexts::text($this->draft instanceof ActivityReportDraftModel ? 'status.generating_again' : 'status.generating_first'))
                ->info();
        }

        if ($problem instanceof GenerationProblem) {
            $callouts[] = Callout::make(DraftTexts::text('problems.'.$problem->value))
                ->description(DraftTexts::text('problems.'.$problem->value.'_help'))
                ->danger();
        }

        if ($this->draft instanceof ActivityReportDraftModel) {
            if ($this->report->periodBlocker() === ClosingBlocker::PeriodChanged) {
                $callouts[] = Callout::make(DraftTexts::text('status.period_changed'))
                    ->description(DraftTexts::text('status.period_changed_help', ['period' => ReportTexts::period($this->draft->period())]))
                    ->warning();
            }
        } elseif (! $this->report->isBeingGenerated()) {
            $callouts[] = Callout::make(DraftTexts::text('status.never_generated'))
                ->description(DraftTexts::text('status.never_generated_help'))
                ->info();
        }

        return $callouts;
    }

    /**
     * What a screen reader is told when the generation begins and when it ends, since the page changes on
     * its own. Always there and first, so what changes is its text; it asks for news while it waits.
     */
    private function announcement(): Html
    {
        $problem = $this->problem();
        $text = match (true) {
            $this->report->isBeingGenerated() => DraftTexts::text('status.generating'),
            $problem instanceof GenerationProblem => DraftTexts::text('problems.'.$problem->value),
            $this->isFinal() => DraftTexts::text('status.closed'),
            $this->draft instanceof ActivityReportDraftModel => DraftTexts::text('status.generated'),
            default => '',
        };
        $poll = $this->report->isBeingGenerated() ? '<div wire:poll.'.self::POLL.' role="presentation"></div>' : '';

        return Html::make(new HtmlString('<div class="fi-sr-only" role="status">'.e($text).'</div>'.$poll));
    }

    /**
     * What the board has to do after writing about the activities; of a closed report, nothing
     *
     * @return list<Callout>
     */
    private function review(): array
    {
        if ($this->isFinal()) {
            return [];
        }

        $callouts = [];

        if ($this->report->status->isEditable() && array_any(Edition::cases(), fn (Edition $edition): bool => $this->reviewed->totals($edition)->outdated)) {
            $callouts[] = $this->notice('outdated')->warning();
        }

        return array_values(array_filter([
            ...$callouts,
            $this->naming('escaped', static fn (ReviewedActivity $activity): bool => $activity->web->hasEscaped),
            $this->naming('unused_input', static fn (ReviewedActivity $activity): bool => $activity->hasUnusedInput()),
        ]));
    }

    /**
     * A notice with the names of the activities it is about, when there are any
     *
     * @param  Closure(ReviewedActivity): bool  $isAbout
     */
    private function naming(string $key, Closure $isAbout): ?Callout
    {
        $ids = $this->reviewed->idsWhere($isAbout);

        return $ids === [] ? null : Callout::make(DraftTexts::choice('notices.'.$key, count($ids)))
            ->description(DraftTexts::text('notices.'.$key.'_help', ['activities' => implode(', ', array_map(fn (string $id): string => '"'.$this->reviewed->activity($id)?->facts->title.'"', $ids))]))
            ->warning();
    }

    /**
     * One for both editions while they say the same, and one of each otherwise
     *
     * @return list<Section>
     */
    private function summaries(ActivityReportDraftModel $draft): array
    {
        $external = $this->reviewed->totals(Edition::External);
        $members = $this->reviewed->totals(Edition::Members);

        return $external == $members
            ? [$this->summary($draft, $external, 'summary', DraftTexts::text('summary.title'))]
            : [
                $this->summary($draft, $external, 'summary_external', DraftTexts::text('summary.title_external')),
                $this->summary($draft, $members, 'summary_members', DraftTexts::text('summary.title_members')),
            ];
    }

    private function summary(ActivityReportDraftModel $draft, EditionTotals $totals, string $name, string $title): Section
    {
        $missing = $totals->withoutAttendance > 0 ? DraftTexts::choice('summary.without_attendance', $totals->withoutAttendance) : null;
        $unknownVolunteers = $totals->withoutVolunteers > 0 ? DraftTexts::choice('summary.without_volunteers', $totals->withoutVolunteers) : null;
        $hasNoData = (int) $totals->noData > 0;
        // Nobody told apart is no 0 of each
        $isSplitUnknown = $hasNoData && $totals->noData === $totals->attendances;
        $mixed = $totals->mixed ? DraftTexts::text('summary.mixed_help') : null;
        $partial = $totals->partial ? DraftTexts::text('summary.partial_help') : null;
        $apart = count($this->reviewed->idsWhere(static fn (ReviewedActivity $activity): bool => ! $activity->counts && ! $activity->isHidden));
        $hidden = count($this->reviewed->idsWhere(static fn (ReviewedActivity $activity): bool => $activity->isHidden));

        return Section::make($title)
            ->description(DraftTexts::text('summary.generated_at', ['period' => ReportTexts::period($draft->period()), 'date' => DraftTexts::moment($this->reviewed->generatedAt)]))
            ->schema([
                $this->figure('activities', DraftTexts::number($totals->activities), [
                    $apart > 0 ? DraftTexts::choice('summary.apart', $apart) : null,
                    $hidden > 0 ? DraftTexts::choice('summary.hidden', $hidden) : null,
                ], name: $name),
                $this->figure('attendances', DraftTexts::number($totals->attendances), [$missing], name: $name),
                // Without this a 0 would pass for «no member came» when it is only that nobody knows
                $this->figure('members', DraftTexts::number($isSplitUnknown ? null : $totals->members), [$hasNoData ? DraftTexts::text('summary.members_help') : null], name: $name),
                $this->figure('non_members', DraftTexts::number($isSplitUnknown ? null : $totals->nonMembers), [DraftTexts::text('summary.non_members_help')], name: $name),
                ...$hasNoData
                    ? [$this->figure('no_data', DraftTexts::number($totals->noData), [DraftTexts::text('summary.no_data_help')], name: $name)]
                    : [],
                $this->figure('people', DraftTexts::atLeast($totals->people), [$this->withoutAccount('people_guests', (int) $totals->guestAttendances), DraftTexts::text('summary.people_help'), $mixed, $partial], name: $name),
                $this->figure('volunteers', DraftTexts::atLeast($totals->volunteers), [DraftTexts::text('summary.volunteers_help'), $this->withoutAccount('volunteers_guests', $totals->guestVolunteers), $unknownVolunteers], name: $name),
            ])
            ->columns(['default' => 2, 'xl' => 4]);
    }

    private function withoutAccount(string $key, int $times): ?string
    {
        return $times > 0 ? DraftTexts::choice('summary.'.$key, $times) : null;
    }

    /**
     * @param  list<string|null>  $help
     */
    private function figure(string $key, string $value, array $help = [], string $group = 'summary', ?string $name = null): TextEntry
    {
        return TextEntry::make(($name ?? $group).'_'.$key)
            ->label(DraftTexts::text($group.'.'.$key))
            ->state($value)
            ->size(TextSize::Large)
            ->helperText(implode(' ', array_filter($help)) ?: null);
    }

    private function members(ActivityReportDraftModel $draft): Section
    {
        $known = $draft->members_closing !== null;
        $day = $draft->members_closing_day;
        $entries = [];

        if ($known) {
            $entries = [
                $this->figure('opening', DraftTexts::number($draft->members_opening), group: 'members'),
                $this->figure('joined', DraftTexts::number($draft->members_joined), group: 'members'),
                $this->figure('left', DraftTexts::number($draft->members_left), group: 'members'),
                $this->figure('closing', DraftTexts::number($draft->members_closing), [$day === null ? null : DraftTexts::text('members.closing_on', ['day' => DraftTexts::day($day)])], 'members'),
            ];

            if ($draft->members_by_age !== null) {
                $entries[] = TextEntry::make('members_ages')
                    ->label(DraftTexts::text('members.ages'))
                    ->state(DraftTexts::ages($draft->members_by_age, (int) $draft->members_without_age))
                    ->listWithLineBreaks()
                    ->columnSpanFull();
            }
        }

        $why = implode(' ', array_filter([
            $draft->members_gap === null ? null : DraftTexts::gap($draft->members_gap->value),
            $draft->members_approximate ? DraftTexts::text('members.approximate') : null,
        ]));

        if ($draft->members_unreadable) {
            $entries[] = Callout::make(DraftTexts::text('members.unreadable'))
                ->description($known ? DraftTexts::text('members.unreadable_kept') : $this->ask('members.unreadable_empty'))
                ->warning()
                ->columnSpanFull();
        } elseif (! $known) {
            $entries[] = $this->figure('closing', DraftTexts::number(null), group: 'members');
        }

        return Section::make(DraftTexts::text('members.title'))
            ->description($why === '' ? null : $why)
            ->schema($entries)
            ->columns(['default' => 2, 'xl' => 4]);
    }

    /**
     * What each module counts, by the names it gives. What could not be read is among the notices.
     *
     * @return list<Section>
     */
    private function internalLife(?InternalLife $life): array
    {
        $sources = [];

        foreach ($life->sources ?? [] as $place => $source) {
            if ($source->totals === null) {
                continue;
            }

            $figures = [];
            foreach ($source->totals as $index => $total) {
                $figures[] = TextEntry::make("internal_life_{$place}_{$index}")
                    ->label($total->label)
                    ->state(DraftTexts::number($total->count))
                    ->size(TextSize::Large);
            }

            $sources[] = Fieldset::make($source->label)->schema($figures)->columns(['default' => 2, 'xl' => 4]);
        }

        return $sources === [] ? [] : [
            Section::make(DraftTexts::text('internal_life.title'))
                ->description(DraftTexts::text('internal_life.help'))
                ->schema($sources),
        ];
    }

    /**
     * What the board wrote of its own, as it reads
     */
    private function texts(): Section
    {
        $signature = $this->texts->signature;
        $entries = [];

        if ($this->texts->introduction !== null) {
            $entries[] = $this->written('introduction', DraftTexts::text('texts.form.introduction'), $this->texts->introduction);
        }

        foreach ($this->texts->sections as $place => $section) {
            $entries[] = $this->written('section_'.$place, $section->title, $section->body)
                ->helperText($section->inExternal && $section->inMembers ? null : DraftTexts::text($section->inMembers ? 'texts.only_members' : 'texts.only_external'));
        }

        if (! $signature->isEmpty()) {
            $where = implode(', ', array_filter([$signature->place, $signature->day instanceof DateTimeImmutable ? DraftTexts::day($signature->day) : null]));
            $entries[] = $this->written('signature', DraftTexts::text('texts.form.signature'), implode("\n", array_filter([...$signature->roles, $where])))
                ->helperText(DraftTexts::text('texts.signature_space'));
        }

        return Section::make(DraftTexts::text('texts.section'))
            ->description($entries === [] ? DraftTexts::text($this->isFinal() ? 'texts.none_closed' : 'texts.none') : null)
            ->schema($entries);
    }

    private function written(string $name, string $title, string $text): TextEntry
    {
        return TextEntry::make('texts_'.$name)->label(ActivityTexts::wrapped($title))->state(ActivityTexts::paragraphs($text));
    }

    /**
     * @return list<Section>
     */
    private function notices(ActivityReportDraftModel $draft): array
    {
        $life = $draft->internalLife();
        // A module that could not be asked by one contract or by both is said once
        $unavailable = array_values(array_unique([...$draft->unavailable_modules, ...$life->unavailableModules ?? []]));
        $notices = [
            ...$draft->upcoming > 0 ? [Callout::make(DraftTexts::choice('notices.upcoming', $draft->upcoming))->description($this->help('upcoming', asks: true))->info()] : [],
            ...$this->sources($draft),
            ...$this->unreadTotals($life),
            ...$draft->modules_unreadable || $life?->modulesUnreadable === true ? [$this->notice('modules_unreadable', asks: true)->danger()] : [],
            ...$unavailable === [] ? [] : [$this->notice('unavailable_modules', ['modules' => implode(', ', $unavailable)], asks: true)->danger()],
            ...$this->membership($draft),
            ...$this->stopped('inactive_modules', $draft->inactive_modules, $life),
            ...$this->stopped('uninstalled_modules', $draft->uninstalled_modules, $life),
            // Only while something can be done about it
            ...$life instanceof InternalLife || $this->isFinal() ? [] : [$this->notice('no_internal_life', asks: true)->info()],
        ];

        return $notices === [] ? [] : [Section::make(DraftTexts::text('notices.title'))->schema($notices)];
    }

    /**
     * @return list<Callout>
     */
    private function sources(ActivityReportDraftModel $draft): array
    {
        $callouts = [];

        foreach ($draft->sources as $source) {
            $outcome = SourceOutcome::from($source['outcome']);

            if ($outcome === SourceOutcome::Read) {
                continue;
            }

            $kept = $this->kept($source['read_at'] === null ? null : new DateTimeImmutable($source['read_at']));

            $callouts[] = $outcome === SourceOutcome::Failed
                ? Callout::make(DraftTexts::text('notices.source_failed', ['source' => $source['label']]))->description($kept)->danger()
                : Callout::make(DraftTexts::text('notices.source_missing', ['source' => $source['label']]))
                    ->description(DraftTexts::text('notices.source_missing_help').' '.$kept)
                    ->warning();
        }

        return $callouts;
    }

    /**
     * Modules that do not run. Nobody knows whether they ever had figures of the internal life, and a report
     * that has none says nothing of it.
     *
     * @param  list<string>  $modules
     * @return list<Callout>
     */
    private function stopped(string $key, array $modules, ?InternalLife $life): array
    {
        return $modules === [] ? [] : [
            Callout::make(DraftTexts::text('notices.'.$key, ['modules' => implode(', ', $modules)]))
                ->description(implode(' ', array_filter([
                    DraftTexts::text('notices.'.$key.'_help'),
                    $life instanceof InternalLife ? DraftTexts::text('notices.stopped_internal_life') : null,
                ])))
                ->info(),
        ];
    }

    /**
     * @return list<Callout>
     */
    private function unreadTotals(?InternalLife $life): array
    {
        return array_map(
            fn (InternalSource $source): Callout => Callout::make(DraftTexts::text('notices.totals_failed', ['source' => $source->label]))->description($this->kept($source->readAt))->danger(),
            $life?->unread() ?? [],
        );
    }

    /**
     * What there still is of a source that could not be read
     */
    private function kept(?DateTimeImmutable $readAt): string
    {
        return $readAt instanceof DateTimeImmutable
            ? DraftTexts::text('notices.source_kept', ['date' => DraftTexts::moment($readAt)])
            : DraftTexts::text('notices.source_never_read');
    }

    /**
     * @return list<Callout>
     */
    private function membership(ActivityReportDraftModel $draft): array
    {
        if ($draft->membership_unreadable) {
            return [$this->notice('membership_unreadable', asks: true)->warning()];
        }

        $why = array_map(DraftTexts::gap(...), $draft->membership_gaps);

        if ((int) $this->reviewed->totals(Edition::Members)->noData > 0 && $why !== []) {
            return [Callout::make(DraftTexts::text('notices.membership_gaps'))->description(implode(' ', $why))->warning()];
        }

        return $draft->membership_approximate ? [Callout::make(DraftTexts::text('notices.membership_approximate'))->info()] : [];
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function notice(string $key, array $replace = [], bool $asks = false): Callout
    {
        return Callout::make(DraftTexts::text('notices.'.$key, $replace))->description($this->help($key, $asks));
    }

    /**
     * What a notice means and, when something can be done about it, what
     */
    private function help(string $key, bool $asks): string
    {
        return implode(' ', array_filter([DraftTexts::text('notices.'.$key.'_help'), $asks ? $this->ask('notices.'.$key.'_ask') : null]));
    }

    /**
     * What the board is asked to do. Of a closed report nothing can be done: it only tells what happened.
     */
    private function ask(string $key): ?string
    {
        return $this->isFinal() ? null : DraftTexts::text($key);
    }

    private function isFinal(): bool
    {
        return $this->report->status === ReportStatus::Closed;
    }

    /**
     * Why the last generation went wrong; a closed report does not say it, and is as it was once reopened
     */
    private function problem(): ?GenerationProblem
    {
        return $this->isFinal() ? null : $this->report->problem();
    }
}
