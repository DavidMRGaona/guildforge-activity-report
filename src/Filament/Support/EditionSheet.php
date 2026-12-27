<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use App\Domain\PeriodActivities\PeriodActivityKind;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Modules\ActivityReport\Domain\Draft\InternalTotal;
use Modules\ActivityReport\Domain\Editions\EditionContents;
use Modules\ActivityReport\Domain\Editions\EditionNote;
use Modules\ActivityReport\Domain\Editions\HowCounted;
use Modules\ActivityReport\Domain\Editions\MemberMovement;
use Modules\ActivityReport\Domain\Editions\PublishedActivity;
use Modules\ActivityReport\Domain\Editions\PublishedCampaign;
use Modules\ActivityReport\Domain\Editions\PublishedInternalLife;
use Modules\ActivityReport\Domain\Editions\PublishedTotals;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Texts\TextSection;

/**
 * An edition of a report in words, ready to be drawn on the printed sheet. It says only what
 * EditionContents has, and nothing that is true only on the day it is printed.
 *
 * @phpstan-type Figure array{label: string, value: string, help: string|null}
 * @phpstan-type Row array{when: list<string>, title: string, details: list<string>, attendees: string, isKnown: bool, isRegistered: bool, members: string, nonMembers: string, noData: string, volunteers: string}
 * @phpstan-type Rows array{title: string, help: string|null, hasNoData: bool, rows: list<Row>}
 */
final readonly class EditionSheet
{
    private function __construct(
        private EditionContents $contents,
        private TimezoneServiceInterface $timezones,
    ) {}

    /**
     * @return array{
     *     siteName: string,
     *     heading: string,
     *     isDraft: bool,
     *     editionName: string|null,
     *     period: string,
     *     until: string|null,
     *     introduction: list<string>,
     *     isEmpty: bool,
     *     summary: list<Figure>,
     *     members: array{title: string, count: string, ages: list<string>},
     *     movement: array{figures: list<Figure>, why: string|null}|null,
     *     tables: list<Rows>,
     *     campaigns: list<array{title: string, sessions: string, sessionsHelp: string|null, players: string, playersHelp: string|null, isRegistered: bool}>,
     *     sessions: Rows|null,
     *     games: list<Figure>,
     *     gamesByPart: list<Figure>,
     *     gamesAreRegistered: bool,
     *     internalLife: array{sources: list<array{title: string, figures: list<Figure>, note: string|null}>, note: string|null}|null,
     *     sections: list<array{title: string, paragraphs: list<string>}>,
     *     annex: Rows|null,
     *     notes: list<array{mark: bool, text: string}>,
     *     roles: list<string>,
     *     signedAt: string|null,
     * }
     */
    public static function of(EditionContents $contents, bool $hasAnnex): array
    {
        $sheet = new self($contents, resolve(TimezoneServiceInterface::class));

        return [
            'siteName' => resolve(SiteBrandingServiceInterface::class)->siteName(),
            'heading' => self::text('heading', ['year' => $contents->year]),
            'isDraft' => ! $contents->isFinal,
            'editionName' => $contents->edition === Edition::Members ? self::text('edition_members') : null,
            'period' => self::text('period', ['start' => self::day($contents->period->startsOn), 'end' => self::day($contents->period->endsOn)]),
            'until' => $contents->until instanceof DateTimeImmutable ? self::text('until', ['date' => DraftTexts::moment($contents->until)]) : null,
            'introduction' => self::paragraphs((string) $contents->introduction),
            'isEmpty' => $contents->activities() === [],
            'summary' => $sheet->summary(),
            'members' => [
                'title' => self::text('members', ['day' => self::day($contents->members->day)]),
                'count' => DraftTexts::number($contents->members->count),
                'ages' => $contents->members->byAge === null ? [] : DraftTexts::ages($contents->members->byAge, $contents->members->withoutAge),
            ],
            'movement' => $sheet->movement(),
            'tables' => array_values(array_filter([
                $sheet->table('events', $contents->events),
                $sheet->table('tournaments', $contents->tournaments),
            ])),
            'campaigns' => array_map(self::campaign(...), $contents->campaigns),
            'sessions' => $sheet->table('sessions_without_campaign', $contents->sessionsWithoutCampaign),
            'games' => $sheet->games(),
            'gamesByPart' => $sheet->gamesByPart(),
            'gamesAreRegistered' => $contents->games->hasRegistrations,
            'internalLife' => $sheet->internalLife(),
            'sections' => array_map(static fn (TextSection $section): array => ['title' => $section->title, 'paragraphs' => self::paragraphs($section->body)], $contents->sections),
            'annex' => $hasAnnex ? $sheet->annex() : null,
            'notes' => array_map(static fn (EditionNote $note): array => ['mark' => $note === EditionNote::Registrations, 'text' => self::text('notes.'.$note->value)], $contents->notes($hasAnnex)),
            'roles' => $contents->signature->roles,
            'signedAt' => $sheet->signedAt(),
        ];
    }

    /**
     * What the browser calls the file when it is saved as PDF
     */
    public static function name(EditionContents $contents): string
    {
        return implode(' - ', array_filter([
            self::text('heading', ['year' => $contents->year]),
            // It stays in the PDF, and whoever gets the external one is not told of another
            $contents->edition === Edition::Members ? DraftTexts::text('editions.members') : null,
            $contents->isFinal ? null : self::text('draft'),
        ]));
    }

    /**
     * @param  array<string, string>  $replace
     */
    public static function text(string $key, array $replace = []): string
    {
        return (string) __('activity-report::messages.print.'.$key, $replace);
    }

    /**
     * @return list<Figure>
     */
    private function summary(): array
    {
        $totals = $this->contents->totals;
        // Nobody told apart is no 0 of each
        $isSplitUnknown = (int) $totals->attendances > 0 && $totals->noData === $totals->attendances;

        return [
            $this->figure('summary.activities', DraftTexts::number($totals->activities)),
            $this->figure('summary.attendances', DraftTexts::number($totals->attendances), $this->without('summary.without_attendance', $totals->withoutAttendance)),
            $this->figure('summary.members', DraftTexts::number($isSplitUnknown ? null : $totals->members)),
            $this->figure('summary.non_members', DraftTexts::number($isSplitUnknown ? null : $totals->nonMembers)),
            ...(int) $totals->noData > 0 ? [$this->figure('summary.no_data', DraftTexts::number($totals->noData))] : [],
            $this->figure('summary.people', DraftTexts::atLeast($totals->people)),
            $this->figure('summary.volunteers', DraftTexts::atLeast($totals->volunteers), implode(' ', array_filter([
                self::text('summary.volunteers_help'),
                $this->without('summary.without_volunteers', $totals->withoutVolunteers),
            ]))),
        ];
    }

    /**
     * With the close at the end, so it adds up at a glance
     *
     * @return array{figures: list<Figure>, why: string|null}|null
     */
    private function movement(): ?array
    {
        $movement = $this->contents->movement;

        return $movement instanceof MemberMovement ? [
            'figures' => [
                $this->figure('movement.opening', DraftTexts::number($movement->opening)),
                $this->figure('movement.joined', DraftTexts::number($movement->joined)),
                $this->figure('movement.left', DraftTexts::number($movement->left)),
                $this->figure('movement.closing', DraftTexts::number($this->contents->members->count), self::text('movement.closing_day', ['day' => self::day($this->contents->members->day)])),
            ],
            'why' => match (true) {
                $movement->isUnreadable => self::text('movement.unknown.unreadable'),
                $movement->gap instanceof MemberHistoryGap => self::text('movement.unknown.'.$movement->gap->value),
                default => null,
            },
        ] : null;
    }

    /**
     * @return list<Figure> none when there were no loose games
     */
    private function games(): array
    {
        $games = $this->contents->games;

        if ($games->sum->activities === 0) {
            return [];
        }

        $isSplitUnknown = $games->sum->isSplitUnknown();

        return [
            $this->figure('games.count', DraftTexts::number($games->sum->activities)),
            $this->figure('games.systems', DraftTexts::number($games->systems === 0 ? null : $games->systems), $this->without('games.without_system', $games->withoutSystem)),
            $this->figure('summary.attendances', DraftTexts::number($games->sum->attendances), $this->without('summary.without_attendance', $games->sum->withoutAttendance)),
            $this->figure('summary.members', DraftTexts::number($isSplitUnknown ? null : $games->sum->members)),
            $this->figure('summary.non_members', DraftTexts::number($isSplitUnknown ? null : $games->sum->nonMembers)),
            ...(int) $games->sum->noData > 0 ? [$this->figure('summary.no_data', DraftTexts::number($games->sum->noData))] : [],
        ];
    }

    /**
     * By month, and the most played systems
     *
     * @return list<Figure>
     */
    private function gamesByPart(): array
    {
        $games = $this->contents->games;
        $areInOneYear = $this->contents->period->startsOn->format('Y') === $this->contents->period->endsOn->format('Y');
        $months = $played = [];

        foreach ($games->byMonth as $month => $count) {
            $months[] = self::written($month.'-01', $areInOneYear ? 'MMMM' : 'MMMM YYYY').': '.DraftTexts::number($count);
        }

        foreach ($games->mostPlayed as $system) {
            $played[] = $system['name'].': '.DraftTexts::number($system['games']);
        }

        return [
            ...$months === [] ? [] : [$this->figure('games.by_month', implode(', ', $months))],
            ...$played === [] ? [] : [$this->figure('games.most_played', implode(', ', $played))],
        ];
    }

    /**
     * By the names each module gives
     *
     * @return array{sources: list<array{title: string, figures: list<Figure>, note: string|null}>, note: string|null}|null
     */
    private function internalLife(): ?array
    {
        $life = $this->contents->internalLife;

        return $life instanceof PublishedInternalLife ? [
            'sources' => array_map(static fn (PublishedTotals $source): array => [
                'title' => $source->label,
                'figures' => array_map(static fn (InternalTotal $total): array => ['label' => $total->label, 'value' => DraftTexts::number($total->count), 'help' => null], $source->totals ?? []),
                'note' => match (true) {
                    $source->totals === null => self::text('internal_life.unread'),
                    $source->until instanceof DateTimeImmutable => self::text('internal_life.until', ['date' => DraftTexts::moment($source->until)]),
                    default => null,
                },
            ], $life->sources),
            'note' => $life->mayBeIncomplete ? self::text('internal_life.may_be_incomplete') : null,
        ] : null;
    }

    /**
     * @return array{title: string, sessions: string, sessionsHelp: string|null, players: string, playersHelp: string|null, isRegistered: bool}
     */
    private static function campaign(PublishedCampaign $campaign): array
    {
        $split = [
            'members' => DraftTexts::number($campaign->members),
            'non_members' => DraftTexts::number($campaign->nonMembers),
            'no_data' => DraftTexts::number($campaign->noData),
        ];

        return [
            'title' => $campaign->title,
            'sessions' => DraftTexts::number($campaign->sessions),
            'sessionsHelp' => $campaign->sessionsInEvents > 0 ? DraftTexts::choice('activities.sessions_in_events', $campaign->sessionsInEvents) : null,
            'players' => $campaign->isPlayersMinimum ? DraftTexts::atLeast($campaign->players) : DraftTexts::number($campaign->players),
            'playersHelp' => $campaign->members === null ? null : self::text((int) $campaign->noData > 0 ? 'players_no_data' : 'players', $split),
            'isRegistered' => $campaign->hasRegistrations,
        ];
    }

    /**
     * @return Rows
     */
    private function annex(): array
    {
        $listed = $this->contents->activities();
        $areAnyWithin = array_any($listed, static fn (PublishedActivity $activity): bool => $activity->isWithin);

        return [
            'title' => self::text('sections.annex'),
            'help' => $areAnyWithin ? self::text('sections.annex_help') : null,
            'hasNoData' => $this->hasNoData($listed),
            'rows' => array_map(fn (PublishedActivity $activity): array => $this->row($activity, isInAnnex: true), $listed),
        ];
    }

    /**
     * @param  list<PublishedActivity>  $activities
     * @return Rows|null
     */
    private function table(string $section, array $activities): ?array
    {
        return $activities === [] ? null : [
            'title' => self::text('sections.'.$section),
            'help' => null,
            'hasNoData' => $this->hasNoData($activities),
            'rows' => array_map(fn (PublishedActivity $activity): array => $this->row($activity), $activities),
        ];
    }

    /**
     * @return Row
     */
    private function row(PublishedActivity $activity, bool $isInAnnex = false): array
    {
        $isWithout = $activity->event === null || $activity->event === $activity->title;

        return [
            'when' => $this->when($activity),
            'title' => $activity->title,
            'details' => array_values(array_filter([
                implode(' · ', array_filter([
                    ...$isInAnnex ? [DraftTexts::text('activities.form.kinds.'.$activity->kind->value), $activity->campaign, $activity->gameSystem] : [],
                    ActivityTexts::terms($activity->place, $activity->access, $activity->memberCents, $activity->nonMemberCents),
                ])),
                $isWithout ? null : match ($activity->kind) {
                    PeriodActivityKind::Tournament => $activity->isWithin ? self::text('part_of', ['event' => (string) $activity->event]) : DraftTexts::text('activities.held_in', ['event' => (string) $activity->event]),
                    default => self::text('part_of', ['event' => (string) $activity->event]),
                },
                ActivityTexts::included($activity->included),
                $activity->description,
            ])),
            'attendees' => DraftTexts::number($activity->attendees),
            'isKnown' => $activity->attendees !== null,
            'isRegistered' => $activity->howCounted === HowCounted::Registered,
            'members' => DraftTexts::number($activity->members),
            'nonMembers' => DraftTexts::number($activity->nonMembers),
            'noData' => DraftTexts::number($activity->noData),
            'volunteers' => $activity->isVolunteersMinimum ? DraftTexts::atLeast($activity->volunteers) : DraftTexts::number($activity->volunteers),
        ];
    }

    /**
     * The day, and its times under it
     *
     * @return list<string>
     */
    private function when(PublishedActivity $activity): array
    {
        $start = $this->timezones->toDisplay($activity->startsAt);
        $end = $activity->endsAt instanceof DateTimeImmutable ? $this->timezones->toDisplay($activity->endsAt) : null;
        $times = match (true) {
            ! $end instanceof DateTimeImmutable || $end <= $start => $start->format('H:i'),
            $end->format('Y-m-d') === $start->format('Y-m-d') => self::text('from_to', ['start' => $start->format('H:i'), 'end' => $end->format('H:i')]),
            default => self::text('until_other_day', ['start' => $start->format('H:i'), 'day' => DraftTexts::day($end), 'end' => $end->format('H:i')]),
        };

        return [DraftTexts::day($start), $times];
    }

    /**
     * @param  list<PublishedActivity>  $activities
     */
    private function hasNoData(array $activities): bool
    {
        return array_any($activities, static fn (PublishedActivity $activity): bool => (int) $activity->noData > 0);
    }

    private function signedAt(): ?string
    {
        $signature = $this->contents->signature;
        $day = $signature->day instanceof DateTimeImmutable ? self::day($signature->day) : null;

        return match (true) {
            $signature->place !== null && $day !== null => self::text('signature.place_and_day', ['place' => $signature->place, 'day' => $day]),
            $signature->place !== null => self::text('signature.place', ['place' => $signature->place]),
            $day !== null => self::text('signature.day', ['day' => $day]),
            default => null,
        };
    }

    /**
     * @return Figure
     */
    private function figure(string $key, string $value, ?string $help = null): array
    {
        return ['label' => self::text($key), 'value' => $value, 'help' => $help];
    }

    /**
     * Each apart, with its own line breaks
     *
     * @return list<string>
     */
    private static function paragraphs(string $text): array
    {
        return array_values(array_filter(explode("\n\n", $text), static fn (string $paragraph): bool => $paragraph !== ''));
    }

    private function without(string $key, int $count): ?string
    {
        return $count > 0 ? trans_choice('activity-report::messages.print.'.$key, $count, ['count' => DraftTexts::number($count)]) : null;
    }

    /**
     * «31 de diciembre de 2026»: a day of the calendar, never moved to another zone
     */
    private static function day(DateTimeInterface $day): string
    {
        return self::written($day->format('Y-m-d'), 'LL');
    }

    private static function written(string $day, string $format): string
    {
        $date = Carbon::parse($day);
        $date->locale(app()->getLocale());

        return $date->isoFormat($format);
    }
}
