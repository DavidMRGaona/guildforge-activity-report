<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit\Editions;

use App\Domain\Authorization\Enums\MemberHistoryGap;
use App\Domain\PeriodActivities\AttendanceBasis;
use App\Domain\PeriodActivities\PeriodActivityKind;
use DateTimeImmutable;
use DateTimeZone;
use Modules\ActivityReport\Domain\Draft\ActivityFacts;
use Modules\ActivityReport\Domain\Draft\ActivityKey;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\AttendanceFigures;
use Modules\ActivityReport\Domain\Draft\AttendanceNotice;
use Modules\ActivityReport\Domain\Draft\Draft;
use Modules\ActivityReport\Domain\Draft\InternalLife;
use Modules\ActivityReport\Domain\Draft\InternalSource;
use Modules\ActivityReport\Domain\Draft\InternalTotal;
use Modules\ActivityReport\Domain\Draft\MemberFigures;
use Modules\ActivityReport\Domain\Draft\People;
use Modules\ActivityReport\Domain\Draft\ReadActivity;
use Modules\ActivityReport\Domain\Draft\ReadingNotes;
use Modules\ActivityReport\Domain\Draft\ReportActivity;
use Modules\ActivityReport\Domain\Draft\SourceAnswer;
use Modules\ActivityReport\Domain\Draft\SourceOutcome;
use Modules\ActivityReport\Domain\Draft\VolunteerFigures;
use Modules\ActivityReport\Domain\Editions\EditionContents;
use Modules\ActivityReport\Domain\Editions\EditionNote;
use Modules\ActivityReport\Domain\Editions\HowCounted;
use Modules\ActivityReport\Domain\Editions\MemberMovement;
use Modules\ActivityReport\Domain\Editions\PublishedActivity;
use Modules\ActivityReport\Domain\Editions\PublishedCampaign;
use Modules\ActivityReport\Domain\Editions\PublishedInternalLife;
use Modules\ActivityReport\Domain\Editions\PublishedTotals;
use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Review\AttendanceCorrection;
use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\ReviewedReport;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use Modules\ActivityReport\Domain\Texts\Signature;
use Modules\ActivityReport\Domain\Texts\TextSection;
use Modules\ActivityReport\Domain\ValueObjects\FiscalYear;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use Modules\ActivityReport\Tests\Support\BuildsWebActivities;
use PHPUnit\Framework\TestCase;

/**
 * What goes in each edition: the one composition the printed view and the spreadsheet are made from
 */
final class EditionContentsTest extends TestCase
{
    use BuildsWebActivities;

    public function test_each_activity_on_its_own_goes_in_its_section_in_the_order_it_was_held(): void
    {
        $contents = $this->contents($this->compose([
            $this->event('late', new People(['a']), '2026-05-20'),
            $this->event('early', new People(['a', 'x'])),
            $this->tournament('cup', new People(['b'])),
            $this->campaignSession('s1', new People(['a']), 'east'),
            $this->campaignSession('s2', new People(['a', 'b']), 'east', day: '2026-04-10'),
            $this->game('g', new People(['c'])),
        ]));

        $this->assertSame(['Early', 'Late'], $this->titles($contents->events));
        $this->assertSame(['Cup'], $this->titles($contents->tournaments));
        $this->assertSame([['Campaña east', 2, 2]], array_map(static fn (PublishedCampaign $campaign): array => [$campaign->title, $campaign->sessions, $campaign->players], $contents->campaigns));
        $this->assertSame([], $contents->sessionsWithoutCampaign);
        $this->assertSame(1, $contents->games->sum->activities);
        $this->assertSame(['Cup', 'Early', 'G', 'S1', 'S2', 'Late'], $this->sorted($contents->activities()));
        $this->assertSame(6, $contents->totals->activities);
    }

    public function test_an_activity_reads_as_the_board_says(): void
    {
        $reviews = [self::EVENTS.' e' => new BoardReview(new Corrections(
            title: 'Jornadas de primavera',
            place: 'Centro cívico',
            description: 'Mesas abiertas',
            attendance: AttendanceCorrection::of(40),
            volunteers: 6,
            memberCents: 0,
        ))];
        $event = $this->contents($this->compose([$this->event('e', new People(['a', 'x']))]), $reviews)->events[0];

        $this->assertSame(['Jornadas de primavera', 'Centro cívico', 'Mesas abiertas', 0, 700], [$event->title, $event->place, $event->description, $event->memberCents, $event->nonMemberCents]);
        // Nobody told apart is no 0 of each
        $this->assertSame([40, null, null, 40], [$event->attendees, $event->members, $event->nonMembers, $event->noData]);
        $this->assertSame([HowCounted::ByTheBoard, 6, false], [$event->howCounted, $event->volunteers, $event->isVolunteersMinimum]);
    }

    public function test_what_is_not_known_is_nothing_and_never_a_zero(): void
    {
        $event = $this->contents($this->compose([$this->event('e', null)]))->events[0];

        $this->assertSame([null, null, null, null, null], [$event->attendees, $event->members, $event->nonMembers, $event->noData, $event->volunteers]);
        $this->assertSame(HowCounted::Unknown, $event->howCounted);
    }

    public function test_how_the_attendance_was_counted_is_told_apart(): void
    {
        $contents = $this->contents($this->compose([$this->event('e', new People(['a'])), $this->tournament('t', new People(['a']))]));

        $this->assertSame(HowCounted::Registered, $contents->events[0]->howCounted);
        $this->assertSame(HowCounted::Attended, $contents->tournaments[0]->howCounted);
    }

    public function test_nothing_hidden_or_of_the_other_edition_is_in_an_edition(): void
    {
        $draft = $this->compose([
            $this->event('open', new People(['a', 'b', 'x'])),
            $this->game('shown', new People(['a']), null, 'open'),
            $this->game('private', new People(['b']), null, 'open'),
            $this->game('hidden', new People(['x']), null, 'open'),
            $this->event('internal', new People(['a'])),
            $this->game('inside', new People(['a']), null, 'internal'),
            $this->game('secret', new People(['c'])),
        ]);
        $contents = fn (Edition $edition): EditionContents => $this->contents($draft, [
            self::GAMES.' private' => new BoardReview(inExternal: false),
            self::GAMES.' hidden' => new BoardReview(isHidden: true),
            self::EVENTS.' internal' => new BoardReview(inExternal: false),
            self::GAMES.' secret' => new BoardReview(isHidden: true),
        ], edition: $edition);

        $external = $contents(Edition::External);
        $this->assertSame(['Open', 'Shown'], $this->sorted($external->activities()));
        $this->assertSame([PeriodActivityKind::GameSession->value => 1], $external->events[0]->included);

        $members = $contents(Edition::Members);
        $this->assertSame(['Inside', 'Internal', 'Open', 'Private', 'Shown'], $this->sorted($members->activities()));
        $this->assertSame([PeriodActivityKind::GameSession->value => 2], array_find($members->events, static fn (PublishedActivity $event): bool => $event->title === 'Open')?->included);
    }

    /**
     * A tournament and its event are one activity, so the event is only named, and only where it goes
     */
    public function test_the_event_of_a_tournament_is_named_only_in_the_editions_it_goes_in(): void
    {
        $draft = $this->compose([$this->event('fair', new People(['a'])), $this->tournament('cup', new People(['a']), null, 'fair')]);
        $reviews = [self::EVENTS.' fair' => new BoardReview(inExternal: false)];

        $this->assertNull($this->contents($draft, $reviews)->tournaments[0]->event);
        $this->assertSame('Fair', $this->contents($draft, $reviews, edition: Edition::Members)->tournaments[0]->event);
        $this->assertSame([], $this->contents($draft, $reviews, edition: Edition::Members)->events);
        $this->assertSame([], $this->contents($draft)->tournaments[0]->included);
    }

    public function test_what_is_within_another_says_so_and_what_left_a_hidden_event_does_not_name_it(): void
    {
        $contents = $this->contents($this->compose([$this->event('e', new People(['a'])), $this->game('g', new People(['a']), null, 'e')]));
        $game = array_find($contents->activities(), static fn (PublishedActivity $activity): bool => $activity->kind === PeriodActivityKind::GameSession);

        $this->assertInstanceOf(PublishedActivity::class, $game);
        $this->assertSame([true, 'E'], [$game->isWithin, $game->event]);
        $this->assertSame([false, null], [$contents->events[0]->isWithin, $contents->events[0]->event]);

        // Its event is of another period, or a draft: the web does not give it
        $alone = $this->contents($this->compose([$this->game('g', new People(['a']), null, 'unknown')]))->activities()[0];
        $this->assertSame([false, null], [$alone->isWithin, $alone->event]);
    }

    public function test_sessions_that_say_no_campaign_go_one_by_one(): void
    {
        $contents = $this->contents($this->compose([$this->campaignSession('s', new People(['a']), 'east')]), byHand: [
            $this->byHand('m', PeriodActivityKind::CampaignSession, 4),
        ]);

        $this->assertCount(1, $contents->campaigns);
        $this->assertSame(['Actividad m'], $this->titles($contents->sessionsWithoutCampaign));
    }

    /**
     * Whoever has no account cannot be told apart from one session to another
     */
    public function test_the_players_of_a_campaign_are_told_apart_only_when_all_are_known(): void
    {
        $players = fn (People ...$sessions): array => array_map(
            static fn (PublishedCampaign $campaign): array => [$campaign->players, $campaign->isPlayersMinimum, $campaign->members, $campaign->nonMembers, $campaign->noData],
            $this->contents($this->compose(array_map(fn (People $people, int|string $session): ReadActivity => $this->campaignSession("s{$session}", $people, 'east'), $sessions, array_keys($sessions))))->campaigns,
        );

        $this->assertSame([[3, false, 2, 1, 0]], $players(new People(['a', 'x']), new People(['a', 'b'])));
        $this->assertSame([[2, true, null, null, null]], $players(new People(['a'], guests: 1), new People(['a'], guests: 1)));
        // Nobody is twice in one session, so its figure is no minimum; but who has no account is not in the split
        $this->assertSame([[2, false, null, null, null]], $players(new People(['a'], guests: 1)));
        $this->assertSame([[1, false, null, null, null]], $players(new People(['z'])));
    }

    public function test_loose_games_are_told_together(): void
    {
        $games = [
            $this->played('g1', 'dnd', 'D&D', '2026-01-31 23:30'),
            $this->played('g2', 'dnd', 'D&D', '2026-03-10 10:00'),
            $this->played('g3', 'cthulhu', 'La llamada', '2026-03-11 10:00'),
            $this->played('g4', null, null, '2026-03-12 10:00'),
        ];
        $games = $this->contents($this->compose($games), byHand: [$this->byHand('m', PeriodActivityKind::GameSession, null)])->games;

        $this->assertSame([5, 4, 1], [$games->sum->activities, $games->sum->attendances, $games->sum->withoutAttendance]);
        $this->assertSame([2, 2], [$games->systems, $games->withoutSystem]);
        $this->assertSame([['name' => 'D&D', 'games' => 2], ['name' => 'La llamada', 'games' => 1]], $games->mostPlayed);
        // The month people see: at 23:30 UTC in January it is already February in Madrid
        $this->assertSame(['2026-02' => 1, '2026-03' => 4], $games->byMonth);
    }

    public function test_only_the_five_most_played_systems_are_named(): void
    {
        $games = [];
        foreach (range(1, 7) as $system) {
            foreach (range(1, $system) as $game) {
                $games[] = $this->played("g{$system}-{$game}", "s{$system}", "Sistema {$system}", '2026-03-10 10:00');
            }
        }

        $this->assertSame(
            ['Sistema 7', 'Sistema 6', 'Sistema 5', 'Sistema 4', 'Sistema 3'],
            array_column($this->contents($this->compose($games))->games->mostPlayed, 'name'),
        );
    }

    public function test_systems_played_alike_go_by_name_and_each_is_its_id(): void
    {
        $games = $this->contents($this->compose([
            $this->played('g1', 'z', 'Zombicide', '2026-03-10 10:00'),
            $this->played('g2', 'c', 'Catan', '2026-03-11 10:00'),
            // Two systems may be called the same, and one may have changed its name
            $this->played('g3', 'b1', 'Bang', '2026-03-12 10:00'),
            $this->played('g4', 'b2', 'Bang', '2026-03-13 10:00'),
            $this->played('g5', 'm', 'Magic', '2026-03-14 10:00'),
            $this->played('g6', 'm', 'Magic: el encuentro', '2026-03-15 10:00'),
        ]))->games;

        $this->assertSame(5, $games->systems);
        $this->assertSame(['Magic: el encuentro' => 2, 'Catan' => 1, 'Zombicide' => 1], array_diff_key(array_column($games->mostPlayed, 'games', 'name'), ['Bang' => 1]));
        $this->assertSame(['Magic: el encuentro', 'Bang', 'Bang', 'Catan', 'Zombicide'], array_column($games->mostPlayed, 'name'));
    }

    /**
     * What an event holds has its people counted in the event
     */
    public function test_the_activities_on_their_own_add_up_to_the_summary(): void
    {
        $contents = $this->contents($this->compose([
            $this->event('e', new People(['a', 'b', 'x'], guests: 2)),
            $this->game('g1', new People(['a']), null, 'e'),
            $this->event('nobody', null),
            $this->tournament('t', new People(['a', 'z'])),
            $this->campaignSession('s', new People(['a', 'b']), 'east'),
            $this->game('g2', new People(['c'], unidentified: 1)),
        ]), [self::TOURNAMENTS.' t' => new BoardReview(new Corrections(attendance: AttendanceCorrection::of(9, 4, 4, 1)))]);
        $own = array_filter($contents->activities(), static fn (PublishedActivity $activity): bool => ! $activity->isWithin);

        $this->assertCount($contents->totals->activities, $own);
        $this->assertSame($contents->totals->attendances, array_sum(array_map(static fn (PublishedActivity $activity): int => (int) $activity->attendees, $own)));
        $this->assertSame($contents->totals->noData, array_sum(array_map(static fn (PublishedActivity $activity): int => (int) $activity->noData, $own)));
        $this->assertSame(1, $contents->totals->withoutAttendance);
    }

    public function test_the_texts_are_the_ones_of_the_edition(): void
    {
        $texts = new BoardTexts('Hola', [
            new TextSection('Para todos', 'Uno'),
            new TextSection('Interno', 'Dos', inExternal: false),
            new TextSection('Oficial', 'Tres', inMembers: false),
        ], new Signature(['Presidencia'], 'Toledo'));
        $titles = static fn (EditionContents $contents): array => array_map(static fn (TextSection $section): string => $section->title, $contents->sections);

        $external = $this->contents($this->compose([]), texts: $texts);
        $this->assertSame('Hola', $external->introduction);
        $this->assertSame(['Para todos', 'Oficial'], $titles($external));
        $this->assertSame(['Presidencia'], $external->signature->roles);
        $this->assertSame(['Para todos', 'Interno'], $titles($this->contents($this->compose([]), texts: $texts, edition: Edition::Members)));
    }

    public function test_how_many_members_there_were_at_the_close_is_told_apart_from_the_rest(): void
    {
        $members = $this->contents($this->compose([]), members: new MemberFigures(
            opening: 40, joined: 10, left: 2, closing: 48, closingDay: '2026-11-20',
            byAge: [['from' => 14, 'to' => 30, 'count' => 21]], withoutAge: 1,
        ))->members;

        $this->assertSame([48, '2026-11-20', 1], [$members->count, $members->day->format('Y-m-d'), $members->withoutAge]);
        $this->assertSame(['count', 'day', 'byAge', 'withoutAge'], array_keys(get_object_vars($members)));
    }

    public function test_only_the_members_are_told_how_many_joined_and_left(): void
    {
        $figures = new MemberFigures(opening: 7019, joined: 7027, left: 7039, closing: 7007, closingDay: '2026-12-31', approximate: true);
        $movement = $this->contents($this->compose([]), members: $figures, edition: Edition::Members)->movement;

        $this->assertInstanceOf(MemberMovement::class, $movement);
        $this->assertSame([7019, 7027, 7039, null, false], [$movement->opening, $movement->joined, $movement->left, $movement->gap, $movement->isUnreadable]);

        // Nowhere in the external one, not only out of sight
        $external = $this->contents($this->compose([]), members: $figures);
        $this->assertNull($external->movement);
        $this->assertStringContainsString('7007', print_r($external, true));
        $this->assertDoesNotMatchRegularExpression('/7019|7027|7039/', print_r($external, true));
    }

    public function test_the_external_edition_does_not_have_why_the_movement_is_not_known_either(): void
    {
        $external = $this->contents($this->compose([]), members: new MemberFigures(closing: 48, closingDay: '2026-12-31', gap: MemberHistoryGap::UntraceableAccounts));

        $this->assertNull($external->movement);
        $this->assertStringNotContainsString('untraceable', print_r($external, true));
    }

    public function test_a_movement_that_is_not_known_is_nothing_and_says_why(): void
    {
        $why = function (MemberFigures $figures): array {
            $movement = $this->contents($this->compose([]), members: $figures, edition: Edition::Members)->movement;
            $this->assertInstanceOf(MemberMovement::class, $movement);
            $this->assertSame([null, null, null], [$movement->opening, $movement->joined, $movement->left]);

            return [$movement->gap, $movement->isUnreadable];
        };

        $this->assertSame([MemberHistoryGap::NotConfigured, false], $why(new MemberFigures(gap: MemberHistoryGap::NotConfigured)));
        // The close may be known alone
        $this->assertSame([MemberHistoryGap::BeforeHistory, false], $why(new MemberFigures(closing: 48, closingDay: '2026-12-31', gap: MemberHistoryGap::BeforeHistory)));
        $this->assertSame([null, true], $why(MemberFigures::unreadable(null)));
        // Nothing was kept, so what matters is that it could not be read now
        $this->assertSame([null, true], $why(MemberFigures::unreadable(new MemberFigures(gap: MemberHistoryGap::FutureDay))));
    }

    /**
     * That a figure is of an earlier reading is said when closing the report, not on paper
     */
    public function test_figures_kept_from_an_earlier_reading_are_said_as_any_other(): void
    {
        $movement = fn (MemberFigures $earlier): ?MemberMovement => $this->contents($this->compose([]), members: MemberFigures::unreadable($earlier), edition: Edition::Members)->movement;

        $known = $movement(new MemberFigures(40, 10, 2, 48, '2026-12-31'));
        $this->assertSame([40, 10, 2, null, false], [$known?->opening, $known?->joined, $known?->left, $known?->gap, $known?->isUnreadable]);

        $onlyTheClose = $movement(new MemberFigures(closing: 48, closingDay: '2026-12-31', gap: MemberHistoryGap::BeforeHistory));
        $this->assertSame([MemberHistoryGap::BeforeHistory, false], [$onlyTheClose?->gap, $onlyTheClose?->isUnreadable]);
    }

    public function test_nobody_joining_is_a_zero_and_not_unknown(): void
    {
        $movement = $this->contents($this->compose([]), members: new MemberFigures(0, 0, 0, 0, '2026-12-31'), edition: Edition::Members)->movement;

        $this->assertSame([0, 0, 0], [$movement?->opening, $movement?->joined, $movement?->left]);
    }

    public function test_when_the_members_are_not_known_the_day_is_the_last_of_the_period(): void
    {
        $members = $this->contents($this->compose([]), members: new MemberFigures(gap: MemberHistoryGap::NotConfigured))->members;

        $this->assertSame([null, '2026-12-31'], [$members->count, $members->day->format('Y-m-d')]);
    }

    public function test_it_is_a_draft_until_it_is_closed(): void
    {
        foreach ([ReportStatus::Draft, ReportStatus::Generating] as $status) {
            $this->assertFalse($this->contents($this->compose([]), status: $status)->isFinal);
        }

        $this->assertTrue($this->contents($this->compose([]), status: ReportStatus::Closed)->isFinal);
    }

    public function test_one_generated_before_its_period_was_over_says_until_when_it_goes(): void
    {
        $generatedAt = new DateTimeImmutable('2026-06-01 12:00:00');

        // Closing it does not make it go further
        foreach ([ReportStatus::Draft, ReportStatus::Closed] as $status) {
            $this->assertEquals($generatedAt, $this->contents($this->compose([]), status: $status, generatedAt: $generatedAt)->until);
        }

        $this->assertNull($this->contents($this->compose([]))->until);
    }

    public function test_a_plain_report_needs_no_notes(): void
    {
        $this->assertSame([], $this->contents($this->compose([]))->notes());
    }

    public function test_each_note_is_there_only_when_it_is_about_something(): void
    {
        $approximate = new ReadingNotes(membershipApproximate: true);

        $this->assertSame([EditionNote::Registrations, EditionNote::AtLeast], $this->contents($this->compose([$this->event('e', new People(['a']))]))->notes());
        $this->assertSame([EditionNote::NoData, EditionNote::AtLeast], $this->contents($this->compose([$this->game('g', new People(['a', 'z']))]))->notes());
        $this->assertSame([EditionNote::AtLeast, EditionNote::Approximate], $this->contents($this->compose([$this->game('g', new People(['a']))]), notes: $approximate)->notes());
        // The board told them apart
        $this->assertSame([EditionNote::AtLeast], $this->contents(
            $this->compose([$this->game('g', new People(['a']))]),
            [self::GAMES.' g' => new BoardReview(new Corrections(attendance: AttendanceCorrection::of(1, 1, 0, 0)))],
            notes: $approximate,
        )->notes());
        $this->assertSame([EditionNote::Approximate], $this->contents($this->compose([]), members: new MemberFigures(closing: 3, approximate: true))->notes());
    }

    public function test_what_is_within_an_event_only_needs_a_note_where_it_is_listed(): void
    {
        $contents = $this->contents(
            $this->compose([$this->event('e', new People(['a'])), $this->game('g', new People(['a', 'z']), null, 'e')]),
            [self::EVENTS.' e' => new BoardReview(new Corrections(attendance: AttendanceCorrection::of(2, 1, 1, 0)))],
        );

        $this->assertSame([EditionNote::AtLeast], $contents->notes());
        $this->assertSame([EditionNote::NoData, EditionNote::AtLeast], $contents->notes(withEveryActivity: true));
    }

    /**
     * The board told the event apart, but what it holds is still told apart by the web
     */
    public function test_approximate_figures_within_an_event_need_their_note_wherever_they_show(): void
    {
        $byTheBoard = [self::EVENTS.' e' => new BoardReview(new Corrections(attendance: AttendanceCorrection::of(2, 1, 1, 0)))];
        $approximate = new ReadingNotes(membershipApproximate: true);

        $withGame = $this->contents($this->compose([$this->event('e', new People(['a'])), $this->game('g', new People(['a']), null, 'e')]), $byTheBoard, notes: $approximate);
        $this->assertNotContains(EditionNote::Approximate, $withGame->notes());
        $this->assertContains(EditionNote::Approximate, $withGame->notes(withEveryActivity: true));

        // The line of the campaign tells its players apart, with or without the annex
        $withSession = $this->contents($this->compose([$this->event('e', new People(['a'])), $this->campaignSession('s', new People(['a']), 'east', 'e')]), $byTheBoard, notes: $approximate);
        $this->assertSame(1, $withSession->campaigns[0]->members);
        $this->assertContains(EditionNote::Approximate, $withSession->notes());
    }

    /**
     * It is told as its tournament, so nothing of its own is on the sheet to need a note
     */
    public function test_the_event_of_a_tournament_is_neither_listed_nor_noted(): void
    {
        $contents = $this->contents($this->compose([$this->event('fair', new People(['a', 'z'])), $this->tournament('cup', new People(['a']), null, 'fair')]));

        $this->assertSame(['Cup'], $this->titles($contents->activities()));
        $this->assertSame([EditionNote::AtLeast], $contents->notes(withEveryActivity: true));
    }

    public function test_a_campaign_alone_brings_its_notes(): void
    {
        $byTheBoard = [self::EVENTS.' e' => new BoardReview(new Corrections(attendance: AttendanceCorrection::of(2, 1, 1, 0)))];
        $noData = $this->contents($this->compose([$this->event('e', new People(['a'])), $this->campaignSession('s', new People(['a', 'z']), 'east', 'e')]), $byTheBoard);
        $this->assertSame([EditionNote::NoData, EditionNote::AtLeast], $noData->notes());

        $session = $this->campaignSession('s', new People(['a']), 'east', 'e');
        $registered = ReadActivity::attendedBy($session->facts, $session->day, AttendanceBasis::ConfirmedRegistrations, new People(['a']), null);
        $this->assertSame([EditionNote::Registrations, EditionNote::AtLeast], $this->contents($this->compose([$this->event('e', new People(['a'])), $registered]), $byTheBoard)->notes());
    }

    public function test_whatever_could_not_be_read_is_said_without_naming_it(): void
    {
        $answered = static fn (SourceOutcome $outcome): ReadingNotes => new ReadingNotes([new SourceAnswer('tournaments.tournament', 'Torneos', $outcome, null)]);

        $this->assertSame([], $this->contents($this->compose([]), notes: $answered(SourceOutcome::Read))->notes());
        // Turned off on purpose, and nobody knows whether they had anything
        $this->assertSame([], $this->contents($this->compose([]), notes: new ReadingNotes(inactiveModules: ['Encuestas'], uninstalledModules: ['Foro']))->notes());

        foreach ([$answered(SourceOutcome::Failed), $answered(SourceOutcome::Missing), new ReadingNotes(unavailableModules: ['Torneos']), new ReadingNotes(modulesUnreadable: true)] as $notes) {
            $this->assertSame([EditionNote::MayBeIncomplete], $this->contents($this->compose([]), notes: $notes)->notes());
        }
    }

    public function test_the_internal_life_is_only_for_the_members(): void
    {
        $life = new InternalLife([
            new InternalSource('forum.activity', 'Foro', true, new DateTimeImmutable('2027-01-10 12:00:00'), [new InternalTotal('posts', 'Mensajes', 7019), new InternalTotal('none', 'Nada', 0)]),
            new InternalSource('surveys.survey', 'Encuestas', false, null, null),
        ], ['Reservas'], true);
        $told = $this->contents($this->compose([]), internalLife: $life, edition: Edition::Members)->internalLife;

        $this->assertInstanceOf(PublishedInternalLife::class, $told);
        $this->assertSame([['Foro', [7019, 0], null], ['Encuestas', null, null]], array_map(static fn (PublishedTotals $source): array => [$source->label, $source->totals === null ? null : array_column($source->totals, 'count'), $source->until], $told->sources));
        $this->assertTrue($told->mayBeIncomplete);

        // Nowhere in the external one, and it has nothing to warn of
        $external = $this->contents($this->compose([]), internalLife: $life);
        $this->assertNull($external->internalLife);
        $this->assertDoesNotMatchRegularExpression('/7019|Foro|Mensajes|Encuestas|Reservas|forum/', print_r($external, true));
        $this->assertSame([], $external->notes());
    }

    public function test_there_is_no_internal_life_when_there_is_nothing_to_say_of_it(): void
    {
        foreach ([null, new InternalLife] as $life) {
            $this->assertNull($this->contents($this->compose([]), internalLife: $life, edition: Edition::Members)->internalLife);
        }

        $onlyAWarning = $this->contents($this->compose([]), internalLife: new InternalLife(unavailableModules: ['Foro']), edition: Edition::Members)->internalLife;
        $this->assertSame([[], true], [$onlyAWarning?->sources, $onlyAWarning?->mayBeIncomplete]);
        // Without its name, that only the board needs
        $this->assertStringNotContainsString('Foro', print_r($onlyAWarning, true));
    }

    /**
     * Whether or not it failed afterwards: next to one of another day it would pass for the whole period
     */
    public function test_figures_read_before_the_end_of_the_period_say_until_when_they_go(): void
    {
        $until = fn (bool $isRead, string $readAt): ?DateTimeImmutable => $this->contents(
            $this->compose([]),
            internalLife: new InternalLife([new InternalSource('forum.activity', 'Foro', $isRead, new DateTimeImmutable($readAt), [new InternalTotal('posts', 'Mensajes', 1)])]),
            edition: Edition::Members,
        )->internalLife?->sources[0]->until;

        foreach ([true, false] as $isRead) {
            $this->assertEquals(new DateTimeImmutable('2026-12-31 23:59:59'), $until($isRead, '2026-12-31 23:59:59'));
            $this->assertNull($until($isRead, '2027-01-01 00:00:00'));
        }
    }

    /**
     * @param  array<string, BoardReview>  $reviews
     * @param  list<ReportActivity>  $byHand
     */
    private function contents(
        Draft $draft,
        array $reviews = [],
        array $byHand = [],
        BoardTexts $texts = new BoardTexts,
        MemberFigures $members = new MemberFigures,
        ReadingNotes $notes = new ReadingNotes,
        ?InternalLife $internalLife = null,
        Edition $edition = Edition::External,
        ReportStatus $status = ReportStatus::Draft,
        DateTimeImmutable $generatedAt = new DateTimeImmutable('2027-01-10 12:00:00'),
    ): EditionContents {
        $period = ReportPeriod::calendarYear(2026);
        $draft = new Draft([...$draft->activities, ...$byHand], $draft->campaigns, $draft->distinct, $draft->counted, $draft->upcoming);

        return EditionContents::of(
            ActivityReport::restore('id', FiscalYear::of('2026'), $period, $status, $generatedAt),
            new ReviewedReport($this->reviewed($draft, $reviews), [], $draft->distinct, $draft->campaigns, $generatedAt, $period),
            $texts,
            $members,
            $notes,
            $internalLife,
            $edition,
            new DateTimeImmutable('2027-01-01 00:00:00'),
            new DateTimeZone('Europe/Madrid'),
        );
    }

    private function played(string $id, ?string $system, ?string $name, string $at): ReadActivity
    {
        return ReadActivity::attendedBy(
            new ActivityFacts(new ActivityKey(self::GAMES, $id), PeriodActivityKind::GameSession, ucfirst($id), new DateTimeImmutable($at, new DateTimeZone('UTC')), gameSystemId: $system, gameSystemName: $name),
            '2026-03-14',
            AttendanceBasis::Actual,
            new People(['a']),
            null,
        );
    }

    private function byHand(string $id, PeriodActivityKind $kind, ?int $attendees): ReportActivity
    {
        $nobodyKnows = AttendanceFigures::unknown(AttendanceNotice::NotKnown);

        return new ReportActivity(
            new ActivityFacts(new ActivityKey(ActivityKey::BY_HAND, $id), $kind, 'Actividad '.$id, new DateTimeImmutable('2026-03-20 18:00')),
            ActivityState::Current,
            $attendees === null ? $nobodyKnows : $nobodyKnows->correctedTo(AttendanceCorrection::of($attendees)),
            new VolunteerFigures(null),
        );
    }

    /**
     * @param  list<PublishedActivity>  $activities
     * @return list<string>
     */
    private function titles(array $activities): array
    {
        return array_map(static fn (PublishedActivity $activity): string => $activity->title, $activities);
    }

    /**
     * By day, and by title the ones of the same moment, whose order means nothing
     *
     * @param  list<PublishedActivity>  $activities
     * @return list<string>
     */
    private function sorted(array $activities): array
    {
        $byDay = [];
        foreach ($activities as $activity) {
            $byDay[$activity->startsAt->format('c')][] = $activity->title;
        }
        $this->assertSame(array_keys($byDay), array_values(array_unique(array_map(static fn (PublishedActivity $activity): string => $activity->startsAt->format('c'), $activities))));
        $titles = [];
        foreach ($byDay as $ofDay) {
            sort($ofDay);
            $titles = [...$titles, ...$ofDay];
        }

        return $titles;
    }
}
