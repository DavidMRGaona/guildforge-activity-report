<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit\Review;

use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\Draft;
use Modules\ActivityReport\Domain\Draft\People;
use Modules\ActivityReport\Domain\Review\AttendanceCorrection;
use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\Contribution;
use Modules\ActivityReport\Domain\Review\CorrectedField;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Domain\Review\DistinctFigures;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\Placement;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Tests\Support\BuildsWebActivities;
use PHPUnit\Framework\TestCase;

/**
 * What the board says over what the web gives, and how it is added up. Everything about different people
 * is checked against who was really there: the figure is never more than them.
 */
final class ReviewedDraftTest extends TestCase
{
    use BuildsWebActivities;

    public function test_what_is_corrected_goes_over_the_web_and_the_rest_stays(): void
    {
        $draft = $this->compose([$this->event('e', new People(['a', 'x']))]);
        $activity = $this->activity($draft, 'e', [self::EVENTS.' e' => $this->corrected(title: '  Jornadas de otoño ', access: PeriodActivityAccess::MembersOnly, memberCents: 0)]);

        $this->assertSame(['Jornadas de otoño', 'Local', PeriodActivityAccess::MembersOnly, 0, 700], [$activity->facts->title, $activity->facts->place, $activity->facts->access, $activity->facts->memberCents, $activity->facts->nonMemberCents]);
        $this->assertSame(['E', 500], [$activity->web->facts->title, $activity->web->facts->memberCents]);
        $this->assertSame(2, $activity->attendance->total);
    }

    public function test_correcting_only_the_total_leaves_everybody_without_data(): void
    {
        $draft = $this->compose([$this->game('g', new People(['a', 'x'])), $this->game('other', new People(['b']))]);

        $totals = $this->totals($draft, [self::GAMES.' g' => $this->corrected(attendance: AttendanceCorrection::of(6))]);
        $this->assertSame([7, 1, 0, 6], [$totals->attendances, $totals->members, $totals->nonMembers, $totals->noData]);

        $totals = $this->totals($draft, [self::GAMES.' g' => $this->corrected(attendance: AttendanceCorrection::of(6, 3, 2, 1))]);
        $this->assertSame([7, 4, 2, 1], [$totals->attendances, $totals->members, $totals->nonMembers, $totals->noData]);
    }

    public function test_corrected_to_zero_is_a_figure_and_not_corrected_is_not_known(): void
    {
        $draft = $this->compose([$this->event('e', null), $this->event('f', null)]);

        $totals = $this->totals($draft, [self::EVENTS.' e' => $this->corrected(attendance: AttendanceCorrection::of(0), volunteers: 0)]);

        $this->assertSame([0, 1, 0, 1], [$totals->attendances, $totals->withoutAttendance, $totals->volunteers, $totals->withoutVolunteers]);
        $this->assertNull($this->totals($draft)->attendances);
    }

    public function test_correcting_an_event_changes_its_figure_and_not_the_ones_of_what_it_holds(): void
    {
        $draft = $this->compose([$this->event('e', new People(['a', 'b', 'x'])), $this->game('g', new People(['a', 'b']), new People(['c']), 'e')]);
        $reviews = [self::EVENTS.' e' => $this->corrected(attendance: AttendanceCorrection::of(40), volunteers: 9)];

        $this->assertSame([1, 40, 40, 9], [$this->totals($draft, $reviews)->activities, $this->totals($draft, $reviews)->attendances, $this->totals($draft, $reviews)->people, $this->totals($draft, $reviews)->volunteers]);
        $this->assertSame([2, 1], [$this->activity($draft, 'g', $reviews)->attendance->total, $this->activity($draft, 'g', $reviews)->volunteers->count]);
    }

    public function test_correcting_what_an_event_holds_adds_nothing_to_the_event(): void
    {
        $draft = $this->compose([$this->event('e', new People(['a', 'b', 'x'])), $this->game('g', new People(['a', 'b']), null, 'e')]);

        $totals = $this->totals($draft, [self::GAMES.' g' => $this->corrected(attendance: AttendanceCorrection::of(50))]);

        $this->assertSame([1, 3, 3], [$totals->activities, $totals->attendances, $totals->people]);
    }

    public function test_hiding_an_event_takes_what_it_holds_with_it(): void
    {
        $draft = $this->compose([
            $this->event('e', new People(['a', 'b', 'x'])),
            $this->game('g', new People(['a', 'b']), new People(['c']), 'e'),
            $this->game('loose', new People(['y']), new People(['a'])),
        ]);
        $hidden = [self::EVENTS.' e' => new BoardReview(isHidden: true)];

        $this->assertSame([], $this->activity($draft, 'g', $hidden)->editions);
        $totals = $this->totals($draft, $hidden);
        $this->assertSame([1, 1, 1, 1, true], [$totals->activities, $totals->attendances, $totals->people, $totals->volunteers, $totals->outdated]);
    }

    public function test_hiding_what_an_event_holds_only_stops_naming_it(): void
    {
        $draft = $this->compose([
            $this->event('e', new People(['a', 'b', 'x'])),
            $this->game('g', new People(['a', 'b']), new People(['c']), 'e'),
        ]);
        $hidden = [self::GAMES.' g' => new BoardReview(isHidden: true)];

        $this->assertSame([], $this->activity($draft, 'g', $hidden)->editions);
        $this->assertEquals($this->totals($draft), $this->totals($draft, $hidden));
    }

    public function test_an_activity_goes_in_the_editions_the_board_says(): void
    {
        $draft = $this->compose([$this->game('g', new People(['a', 'b'])), $this->game('other', new People(['a']))]);
        $reviews = [self::GAMES.' g' => new BoardReview(inExternal: false)];

        $this->assertSame([1, 1], [$this->totals($draft, $reviews)->activities, $this->totals($draft, $reviews)->people]);
        $members = $this->totals($draft, $reviews, Edition::Members);
        $this->assertSame([2, 2, false], [$members->activities, $members->people, $members->outdated]);
    }

    public function test_generating_again_tells_the_different_people_of_each_edition(): void
    {
        $games = [$this->game('g', new People(['a', 'b'])), $this->game('g2', new People(['c', 'x'])), $this->game('g3', new People(['a', 'c', 'y']))];
        $reviews = [self::GAMES.' g' => new BoardReview(inExternal: false)];

        $after = $this->compose($games, before: $this->compose($games), reviews: $reviews);

        $this->assertSame([4, 5], [$this->totals($after, $reviews)->people, $this->totals($after, $reviews, Edition::Members)->people]);
        $this->assertFalse($this->totals($after, $reviews)->outdated);
    }

    /**
     * Thirty people in fifteen games of two; with ten games hidden only ten are left for sure
     */
    public function test_the_different_people_are_never_more_than_there_were_while_it_is_not_generated_again(): void
    {
        $games = array_map(fn (int $game): object => $this->game("g{$game}", new People(["p{$game}", "q{$game}"]), new People(["d{$game}"])), range(1, 15));
        $draft = $this->compose($games);
        $this->assertSame([30, 15], [$this->totals($draft)->people, $this->totals($draft)->volunteers]);

        $hidden = [];
        foreach (range(1, 10) as $game) {
            $hidden[self::GAMES." g{$game}"] = new BoardReview(isHidden: true);
            $totals = $this->totals($draft, $hidden);
            $this->assertSame([30 - 2 * $game, 15 - $game, true], [$totals->people, $totals->volunteers, $totals->outdated]);
        }
        $this->assertEquals($this->totals($draft), $this->totals($draft, array_map(static fn (): BoardReview => new BoardReview, $hidden)));
    }

    /**
     * The same two people at every game: hiding any leaves two, and the figure may fall short but never
     * go over
     */
    public function test_with_the_same_people_everywhere_the_figure_only_falls_short(): void
    {
        $draft = $this->compose(array_map(fn (int $game): object => $this->game("g{$game}", new People(['a', 'x'])), range(1, 5)));

        $this->assertSame(2, $this->totals($draft, [self::GAMES.' g1' => new BoardReview(isHidden: true)])->people);
    }

    public function test_fewer_people_than_the_web_says_are_not_counted_as_the_ones_it_knows(): void
    {
        $games = [$this->game('g', new People(['a', 'b', 'c', 'x', 'y'])), $this->game('other', new People(['z']))];
        $draft = $this->compose($games);
        $reviews = [self::GAMES.' g' => $this->corrected(attendance: AttendanceCorrection::of(2))];

        // Two of the five came, and the one of the other game may be one of them
        $this->assertSame(2, $this->totals($draft, $reviews)->people);
        $after = $this->compose($games, before: $draft, reviews: $reviews);
        $this->assertSame([2, true, false], [$this->totals($after, $reviews)->people, $this->totals($after, $reviews)->partial, $this->totals($after, $reviews)->outdated]);

        // Withdrawn after generating with it, the people of the web were never in the figure
        $this->assertSame([5, true], [$this->totals($after)->people, $this->totals($after)->outdated]);
    }

    public function test_the_same_total_with_another_split_keeps_who_they_were(): void
    {
        $games = [$this->game('g', new People(['a', 'x'], guests: 1)), $this->game('other', new People(['b', 'c']))];
        $reviews = [self::GAMES.' g' => $this->corrected(attendance: AttendanceCorrection::of(3, 3, 0, 0))];
        $draft = $this->compose($games, reviews: $reviews);

        // Everybody is a member for the board, so how many came without an account is not known
        $this->assertSame([4, 0, false], [$this->totals($draft, $reviews)->people, $this->totals($draft, $reviews)->guestAttendances, $this->totals($draft, $reviews)->partial]);
    }

    /**
     * Ten attendees nobody can identify, four of them at one game that had only two
     */
    public function test_the_least_people_of_an_event_follow_what_is_corrected_of_what_it_holds(): void
    {
        $activities = [$this->event('e', new People(unidentified: 10)), $this->game('g', new People(unidentified: 4), null, 'e')];
        $draft = $this->compose($activities);
        $this->assertSame(4, $this->totals($draft)->people);
        $reviews = [self::GAMES.' g' => $this->corrected(attendance: AttendanceCorrection::of(2))];

        $this->assertSame([10, 2], [$this->totals($draft, $reviews)->attendances, $this->totals($draft, $reviews)->people]);
        $this->assertSame(2, $this->totals($this->compose($activities, before: $draft, reviews: $reviews), $reviews)->people);
    }

    public function test_an_event_whose_games_had_fewer_volunteers_has_only_a_minimum(): void
    {
        $activities = [
            $this->event('e', new People(['a'])),
            $this->game('g1', new People(['a']), new People(['p', 'q', 'r']), 'e'),
            $this->game('g2', new People(['a']), new People(['p', 's']), 'e'),
        ];
        $draft = $this->compose($activities);
        $this->assertSame([4, false], [$this->activity($draft, 'e')->volunteers->count, $this->activity($draft, 'e')->volunteers->partial]);
        $reviews = [self::GAMES.' g1' => $this->corrected(volunteers: 1)];

        // p and s, and whoever ran the first may be one of them
        $this->assertSame([2, true], [$this->activity($draft, 'e', $reviews)->volunteers->count, $this->activity($draft, 'e', $reviews)->volunteers->partial]);
        $this->assertLessThanOrEqual(2, $this->totals($draft, $reviews)->volunteers);
        $this->assertSame(2, $this->totals($this->compose($activities, before: $draft, reviews: $reviews), $reviews)->volunteers);
    }

    public function test_the_volunteers_said_of_an_event_are_not_added_to_the_ones_of_its_games(): void
    {
        $activities = [$this->event('e', new People(['a'])), $this->game('g', new People(['a']), new People(['p', 'q', 'r'], guests: 1), 'e')];
        $reviews = [self::EVENTS.' e' => $this->corrected(volunteers: 2)];

        foreach ([$this->compose($activities), $this->compose($activities, reviews: $reviews)] as $draft) {
            $this->assertSame([2, 0], [$this->totals($draft, $reviews)->volunteers, $this->totals($draft, $reviews)->guestVolunteers]);
        }
    }

    /**
     * A tournament is told with its event, so whoever the board says ran the event ran at least that: the
     * form of the event says so
     */
    public function test_the_volunteers_said_of_the_event_of_a_tournament_are_a_minimum_of_the_tournament(): void
    {
        $draft = $this->compose([$this->event('e', new People(['a'])), $this->tournament('t', new People(['a']), new People(['p', 'q']), 'e')]);
        $volunteers = function (array $reviews) use ($draft): array {
            $tournament = $this->activity($draft, 't', $reviews)->volunteers;

            return [$tournament->count, $tournament->partial, $this->totals($draft, $reviews)->volunteers];
        };
        $ofTheEvent = [self::EVENTS.' e' => $this->corrected(volunteers: 9)];

        $this->assertSame([2, false, 2], $volunteers([]));
        $this->assertSame([9, true, 9], $volunteers($ofTheEvent));
        // The exact figure is the one of the tournament
        $this->assertSame([4, false, 4], $volunteers([...$ofTheEvent, self::TOURNAMENTS.' t' => $this->corrected(volunteers: 4)]));
    }

    public function test_what_the_web_no_longer_gives_counts_again_only_when_it_is_kept(): void
    {
        $first = $this->compose([$this->game('g', new People(['a', 'b'])), $this->game('other', new People(['x']))]);
        $gone = $this->compose([$this->game('other', new People(['x']))], before: $first);
        $kept = [self::GAMES.' g' => new BoardReview(isKept: true)];

        $this->assertSame([1, 1], [$this->totals($gone)->activities, $this->totals($gone)->attendances]);
        $this->assertSame([2, 3, 2, true], [$this->totals($gone, $kept)->activities, $this->totals($gone, $kept)->attendances, $this->totals($gone, $kept)->people, $this->totals($gone, $kept)->outdated]);

        $again = $this->compose([$this->game('other', new People(['x']))], before: $gone, reviews: $kept);
        $this->assertSame(ActivityState::Gone, $this->find($again, 'g')->state);
        $this->assertSame([3, 2, false], [$this->totals($again, $kept)->attendances, $this->totals($again, $kept)->people, $this->totals($again, $kept)->outdated]);
    }

    public function test_a_game_kept_goes_back_within_its_event(): void
    {
        $event = $this->event('e', new People(['a', 'b', 'x']));
        $first = $this->compose([$event, $this->game('g', new People(['a', 'b']), new People(['c']), 'e')]);
        $kept = [self::GAMES.' g' => new BoardReview(isKept: true)];
        $gone = $this->compose([$event], before: $first);

        $this->assertSame([1, 3], [$this->totals($gone, $kept)->activities, $this->totals($gone, $kept)->attendances]);
        $again = $this->compose([$event], before: $gone, reviews: $kept);
        $this->assertSame('e', $this->find($again, 'g')->parent?->id);
        $this->assertSame(1, $this->find($again, 'e')->volunteers->count);
    }

    /**
     * Whether whoever ran the one kept is among the ones of the others cannot be told
     */
    public function test_an_event_with_a_game_kept_since_has_only_a_minimum_of_volunteers(): void
    {
        $event = $this->event('e', new People(['a', 'b', 'x']));
        $other = $this->game('other', new People(['a']), new People(['p']), 'e');
        $first = $this->compose([$event, $other, $this->game('g', new People(['a', 'b']), new People(['q', 'r']), 'e')]);
        $gone = $this->compose([$event, $other], before: $first);
        $this->assertSame([1, false], [$this->activity($gone, 'e')->volunteers->count, $this->activity($gone, 'e')->volunteers->partial]);

        $kept = $this->activity($gone, 'e', [self::GAMES.' g' => new BoardReview(isKept: true)]);
        $this->assertSame([2, true], [$kept->volunteers->count, $kept->volunteers->partial]);
    }

    public function test_a_game_that_is_a_session_now_is_not_kept_or_it_would_count_twice(): void
    {
        $first = $this->compose([$this->game('g', new People(['a', 'x']))]);
        $kept = [self::GAMES.' g' => new BoardReview(isKept: true)];
        $after = $this->compose([$this->campaignSession('g', new People(['a', 'x']), 'c1')], before: $first, reviews: $kept);

        $old = $this->reviewed($after, $kept)->activities[self::GAMES.' g'];
        $this->assertSame([false, false, false], [$old->counts, $old->canBeKept(), $old->isKept()]);
        $this->assertSame([1, 2], [$this->totals($after, $kept)->activities, $this->totals($after, $kept)->attendances]);
    }

    public function test_one_that_is_kept_leaves_with_the_period_and_comes_back(): void
    {
        $first = $this->compose([$this->game('g', new People(['a']), day: '2026-05-20')]);
        $kept = [self::GAMES.' g' => new BoardReview(isKept: true)];
        $gone = $this->compose([], before: $first, reviews: $kept);
        $this->assertSame(1, $this->totals($gone, $kept)->activities);

        foreach ([[self::GAMES], []] as $answered) {
            $out = $this->compose([], before: $gone, answered: $answered, until: '2026-05-01', reviews: $kept);
            $this->assertSame([ActivityState::OutOfPeriod, 0], [$this->find($out, 'g')->state, $this->totals($out, $kept)->activities]);
            $this->assertSame(1, $this->totals($this->compose([], before: $out, answered: $answered, reviews: $kept), $kept)->activities);
        }
    }

    public function test_one_added_by_hand_counts_and_is_never_gone(): void
    {
        $games = [$this->game('g', new People(['a', 'b']))];
        $before = $this->withManual($this->compose($games), 12);
        $this->assertSame([2, 14, 12, true], [$this->totals($before)->activities, $this->totals($before)->attendances, $this->totals($before)->people, $this->totals($before)->outdated]);

        $after = $this->compose($games, before: $before);
        $this->assertSame([ActivityState::Current, 12], [$this->find($after, 'by-hand')->state, $this->attendanceOf($after, 'by-hand')['total']]);
        $this->assertSame([2, 14, 12, false, true, false], [$this->totals($after)->activities, $this->totals($after)->attendances, $this->totals($after)->people, $this->totals($after)->outdated, $this->totals($after)->partial, $this->totals($after)->mixed]);

        $out = $this->compose([], before: $after, until: '2026-03-01');
        $this->assertSame([ActivityState::OutOfPeriod, 0], [$this->find($out, 'by-hand')->state, $this->totals($out)->activities]);
        $this->assertSame(ActivityState::Current, $this->find($this->compose([], before: $out, answered: []), 'by-hand')->state);
    }

    public function test_a_campaign_without_one_of_its_sessions_keeps_only_a_minimum(): void
    {
        $sessions = [
            $this->campaignSession('s1', new People(['a', 'b', 'x']), 'c1'),
            $this->campaignSession('s2', new People(['a', 'c']), 'c1', day: '2026-04-10'),
        ];
        $draft = $this->compose($sessions);
        $hidden = [self::SESSIONS.' s1' => new BoardReview(inExternal: false)];

        $external = $this->reviewed($draft, $hidden)->campaigns(Edition::External, $draft->campaigns);
        $this->assertSame([1, 2, null, true], [$external[0]->sessions, $external[0]->players, $external[0]->members, $external[0]->partial]);
        $members = $this->reviewed($draft, $hidden)->campaigns(Edition::Members, $draft->campaigns);
        $this->assertSame([2, 4, 3, false], [$members[0]->sessions, $members[0]->players, $members[0]->members, $members[0]->partial]);

        $again = $this->compose($sessions, before: $draft, reviews: $hidden);
        $external = $this->reviewed($again, $hidden)->campaigns(Edition::External, $again->campaigns);
        $this->assertSame([1, 2, 2, false], [$external[0]->sessions, $external[0]->players, $external[0]->members, $external[0]->partial]);
    }

    /**
     * Ten players the web said, three the board: when the sessions cannot be read again the ten do not
     * come back
     */
    public function test_the_players_known_before_a_correction_do_not_come_back_when_the_sessions_fail(): void
    {
        $draft = $this->compose([$this->campaignSession('s', new People(guests: 10), 'c1')]);
        $reviews = [self::SESSIONS.' s' => $this->corrected(attendance: AttendanceCorrection::of(3))];

        $after = $this->compose([], before: $draft, answered: [], reviews: $reviews);

        $this->assertSame([3, true], [$after->campaigns[0]->players, $after->campaigns[0]->partial]);
    }

    public function test_what_the_web_changes_after_a_correction_is_told_and_the_correction_stays(): void
    {
        $draft = $this->compose([$this->game('g', new People(['a', 'x']))]);
        $corrections = new Corrections(title: 'Otra', attendance: AttendanceCorrection::of(5));
        $review = new BoardReview()->corrected($corrections, true, true, $this->find($draft, 'g'));

        $this->assertSame([], $review->changedOnTheWeb($this->find($draft, 'g')));
        $after = $this->compose([$this->game('g', new People(['a', 'x', 'b']))], before: $draft, reviews: [self::GAMES.' g' => $review]);
        $this->assertSame([CorrectedField::Attendance], $review->changedOnTheWeb($this->find($after, 'g')));
        $this->assertSame([5, 'Otra'], [$this->activity($after, 'g', [self::GAMES.' g' => $review])->attendance->total, $this->activity($after, 'g', [self::GAMES.' g' => $review])->facts->title]);
    }

    public function test_only_who_was_a_member_changing_is_told_when_the_split_is_corrected(): void
    {
        $draft = $this->compose([$this->game('g', new People(['a', 'x']))]);
        $activity = $this->find($draft, 'g');
        $seen = ['attendance' => [2, 2, 0, 0]];

        $this->assertSame([], new BoardReview(new Corrections(attendance: AttendanceCorrection::of(5)), seen: $seen)->changedOnTheWeb($activity));
        $this->assertSame([CorrectedField::Attendance], new BoardReview(new Corrections(attendance: AttendanceCorrection::of(5, 5, 0, 0)), seen: $seen)->changedOnTheWeb($activity));
    }

    public function test_what_was_said_of_an_activity_that_is_no_longer_shown_is_told(): void
    {
        $tournament = $this->tournament('t', new People(['a']), null, 'e');
        $event = $this->event('e', new People(['a', 'x']));
        $corrections = new Corrections(title: 'Copa');
        $reviews = [
            self::TOURNAMENTS.' t' => new BoardReview($corrections),
            self::GAMES.' g' => new BoardReview(isHidden: true),
        ];
        $first = $this->compose([$event, $tournament, $this->game('g', new People(['a']))], reviews: $reviews);
        $this->assertFalse($this->activity($first, 't', $reviews)->hasUnusedInput());

        $after = $this->compose([$event, $tournament, $this->game('new', new People(['x']), null, 'e'), $this->campaignSession('g', new People(['a']), 'c1')], before: $first, reviews: $reviews);
        $this->assertTrue($this->activity($after, 't', $reviews)->hasUnusedInput());
        // Hidden as a game, and shown again as a session
        $this->assertTrue($this->reviewed($after, $reviews)->activities[self::GAMES.' g']->hasUnusedInput());
        $this->assertFalse($this->activity($after, 'e', $reviews)->hasUnusedInput());

        // Written of it where it is now
        $within = [self::TOURNAMENTS.' t' => new BoardReview($corrections, placement: Placement::Within)];
        $this->assertFalse($this->activity($after, 't', $within)->hasUnusedInput());
    }

    /**
     * A fair of two hundred people written by hand, counted and then deleted
     */
    public function test_one_that_is_deleted_takes_what_it_added_with_it(): void
    {
        $games = [$this->game('g', new People(['a', 'b']), new People(['c']))];
        $draft = $this->compose($games, before: $this->withManual($this->withManual($this->compose($games), 200, 30), 150, 20, 'other'));
        $this->assertSame([200, 30], [$this->totals($draft)->people, $this->totals($draft)->volunteers]);

        $left = $draft;
        foreach (['by-hand', 'other'] as $id) {
            $left = $this->withoutManual($left, $id);
            $this->assertTrue($this->totals($left)->outdated);
        }
        $this->assertSame([2, 1], [$this->totals($left)->people, $this->totals($left)->volunteers]);
        $this->assertFalse($this->totals($this->compose($games, before: $left))->outdated);
    }

    public function test_deleting_one_that_was_never_counted_changes_nothing(): void
    {
        $distinct = new DistinctFigures(5, 2);

        $this->assertEquals($distinct, $distinct->without(new Contribution));
        $this->assertSame([0, 0, true], [$distinct->without(new Contribution(9, 9, 9))->people, $distinct->without(new Contribution(9, 9, 9))->volunteers, $distinct->without(new Contribution(9, 9, 9))->outdated]);
    }

    public function test_a_campaign_left_with_no_known_session_has_no_players(): void
    {
        $known = $this->campaignSession('s1', new People(['a', 'x']), 'c1');
        $unknown = $this->campaignSession('s2', null, 'c1', day: '2026-04-10');
        $draft = $this->compose([$known, $unknown]);
        $hidden = [self::SESSIONS.' s1' => new BoardReview(isHidden: true)];

        $campaign = $this->reviewed($draft, $hidden)->campaigns(Edition::External, $draft->campaigns)[0];
        $this->assertSame([1, null, false], [$campaign->sessions, $campaign->players, $campaign->partial]);

        // The web no longer gives the only known one
        $this->assertNull($this->compose([$unknown], before: $draft)->campaigns[0]->players);
        $this->assertNull($this->compose([$unknown], before: $draft, reviews: $hidden)->campaigns[0]->players);
    }

    /**
     * Its people and its volunteers were counted in the event while it was kept
     */
    public function test_letting_go_of_a_game_takes_what_the_event_had_only_from_it(): void
    {
        $event = $this->event('e', new People(unidentified: 10));
        $kept = [self::GAMES.' g' => new BoardReview(isKept: true)];
        $first = $this->compose([$event, $this->game('g', new People(unidentified: 4), new People(['p', 'q']), 'e'), $this->game('h', new People(unidentified: 1), new People(['r']), 'e')]);
        $draft = $this->compose([$event, $this->game('h', new People(unidentified: 1), new People(['r']), 'e')], before: $first, reviews: $kept);
        // Who ran the one that is kept is not known any more: they may be the one of the other
        $this->assertSame([4, 2], [$this->totals($draft, $kept)->people, $this->activity($draft, 'e', $kept)->volunteers->count]);

        $this->assertSame([10, 1, 1], [$this->totals($draft)->attendances, $this->totals($draft)->people, $this->activity($draft, 'e')->volunteers->count]);
        $this->assertSame([1, 1], [$this->totals($draft)->volunteers, $this->totals($this->compose([$event, $this->game('h', new People(unidentified: 1), new People(['r']), 'e')], before: $draft))->volunteers]);
    }

    public function test_a_kept_event_keeps_the_volunteers_last_known(): void
    {
        $kept = [self::EVENTS.' e' => new BoardReview(isKept: true)];
        $first = $this->compose([$this->event('e', new People(['a', 'x'])), $this->game('g', new People(['a']), new People(['p', 'q']), 'e')]);
        $gone = $this->compose([], before: $first);
        $this->assertSame(2, $this->activity($gone, 'e', $kept)->volunteers->count);

        $again = $this->compose([], before: $gone, reviews: $kept);
        $this->assertSame([2, 2], [$this->activity($again, 'e', $kept)->volunteers->count, $this->totals($again, $kept)->volunteers]);
        $this->assertSame(2, $this->activity($this->compose([], before: $again, reviews: $kept), 'e', $kept)->volunteers->count);
    }

    /**
     * The game goes on without its event and with fewer people running it
     */
    public function test_a_kept_event_does_not_bring_back_volunteers_its_games_no_longer_have(): void
    {
        $kept = [self::EVENTS.' e' => new BoardReview(isKept: true)];
        $first = $this->compose([$this->event('e', new People(['a', 'x'])), $this->game('g', new People(['a']), new People(['p', 'q', 'r']), 'e')]);
        $gone = $this->compose([$this->game('g', new People(['a']), new People(['p']), 'e')], before: $first);

        $this->assertSame([1, true, 1], [$this->activity($gone, 'e', $kept)->volunteers->count, $this->activity($gone, 'e', $kept)->volunteers->partial, $this->totals($gone, $kept)->volunteers]);
    }

    /**
     * It is a session of a campaign still to come: held and to be held at once
     */
    public function test_one_that_is_something_else_still_to_come_is_not_kept(): void
    {
        $first = $this->compose([$this->game('g', new People(['a']))]);
        $kept = [self::GAMES.' g' => new BoardReview(isKept: true)];
        $session = $this->facts(self::SESSIONS, 'g', PeriodActivityKind::CampaignSession, '2026-11-01', null, 'c1');

        $after = $this->compose([], [$session], $first, reviews: $kept);
        $this->assertSame([false, false], [$this->activity($after, 'g', $kept)->canBeKept(), $this->activity($after, 'g', $kept)->counts]);
        // Nor while the source that says so does not answer
        $this->assertFalse($this->activity($this->compose([], before: $after, answered: [self::GAMES], reviews: $kept), 'g', $kept)->canBeKept());
        $this->assertTrue($this->activity($this->compose([], before: $after, reviews: $kept), 'g', $kept)->canBeKept());
    }

    public function test_people_without_an_account_are_never_more_than_the_non_members_of_the_board(): void
    {
        $draft = $this->compose([$this->game('g', new People(['a', 'b', 'c'], guests: 7))]);
        $guests = fn (AttendanceCorrection $correction): ?int => $this->totals($draft, [self::GAMES.' g' => $this->corrected(attendance: $correction)])->guestAttendances;

        $this->assertSame([0, 7, 7, 0], [$guests(AttendanceCorrection::of(10, 8, 2, 0)), $guests(AttendanceCorrection::of(10, 3, 7, 0)), $guests(AttendanceCorrection::of(10)), $guests(AttendanceCorrection::of(11))]);
    }

    public function test_people_nobody_can_identify_are_never_more_than_the_ones_the_board_has_no_data_of(): void
    {
        $draft = $this->compose([$this->game('g', new People(['a', 'b'], unidentified: 3))]);
        $unidentified = fn (AttendanceCorrection $correction): ?int => $this->activity($draft, 'g', [self::GAMES.' g' => $this->corrected(attendance: $correction)])->attendance->unidentified;

        $this->assertSame([null, 3, 3], [$unidentified(AttendanceCorrection::of(5, 3, 0, 2)), $unidentified(AttendanceCorrection::of(5, 1, 1, 3)), $unidentified(AttendanceCorrection::of(5))]);
    }

    /**
     * Ten attendees counted more than once, four of them for sure. Said to be ten again with another split
     */
    public function test_an_event_with_the_same_total_keeps_its_least_people(): void
    {
        $draft = $this->compose([$this->event('e', new People(unidentified: 10)), $this->game('g', new People(unidentified: 4), null, 'e')]);
        $same = [self::EVENTS.' e' => $this->corrected(attendance: AttendanceCorrection::of(10, 5, 5, 0))];

        $this->assertSame([10, 4], [$this->totals($draft, $same)->attendances, $this->totals($draft, $same)->people]);
        $this->assertSame(2, $this->totals($draft, [...$same, self::GAMES.' g' => $this->corrected(attendance: AttendanceCorrection::of(2))])->people);
    }

    public function test_what_was_written_of_one_that_did_not_count_is_not_told_as_left_behind(): void
    {
        $gone = $this->compose([], before: $this->compose([$this->game('g', new People(['a']))]));

        $this->assertFalse($this->activity($gone, 'g', [self::GAMES.' g' => new BoardReview(new Corrections('Otra'), placement: Placement::Apart)])->hasUnusedInput());
        $this->assertTrue($this->activity($gone, 'g', [self::GAMES.' g' => $this->corrected('Otra')])->hasUnusedInput());
    }

    private function corrected(mixed ...$corrections): BoardReview
    {
        return new BoardReview(new Corrections(...$corrections));
    }

    /**
     * @param  array<string, BoardReview>  $reviews
     */
    private function activity(Draft $draft, string $id, array $reviews = []): ReviewedActivity
    {
        return $this->reviewed($draft, $reviews)->activities[$this->find($draft, $id)->facts->key->value()];
    }
}
