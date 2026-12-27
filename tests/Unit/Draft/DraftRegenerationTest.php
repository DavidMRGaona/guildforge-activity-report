<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit\Draft;

use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\PeriodActivities\PeriodActivityKind;
use Modules\ActivityReport\Domain\Draft\ActivityKey;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\AttendanceFigures;
use Modules\ActivityReport\Domain\Draft\AttendanceNotice;
use Modules\ActivityReport\Domain\Draft\Draft;
use Modules\ActivityReport\Domain\Draft\People;
use Modules\ActivityReport\Domain\Draft\ReadActivity;
use Modules\ActivityReport\Domain\Draft\ReportActivity;
use Modules\ActivityReport\Domain\Draft\VolunteerFigures;
use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Tests\Support\BuildsWebActivities;
use PHPUnit\Framework\TestCase;

/**
 * What stays of a report when it is generated again. Only a source that answers changes what it gave.
 */
final class DraftRegenerationTest extends TestCase
{
    use BuildsWebActivities;

    public function test_figures_change_and_new_activities_come_in(): void
    {
        $before = $this->compose([$this->game('g', new People(['a']))]);

        $after = $this->compose([$this->game('g', new People(['a', 'x'])), $this->game('new', new People(['b']))], before: $before);

        $this->assertSame(2, $this->attendanceOf($after, 'g')['total']);
        $this->assertSame([2, 3], [$this->totals($after)->activities, $this->totals($after)->attendances]);
    }

    public function test_what_the_web_no_longer_gives_is_marked_and_comes_back(): void
    {
        $first = $this->compose([$this->game('g', new People(['a']), new People(['dm'])), $this->game('other', new People(['b']))]);

        $gone = $this->compose([$this->game('other', new People(['b']))], before: $first);

        $this->assertSame(ActivityState::Gone, $this->find($gone, 'g')->state);
        $this->assertSame(1, $this->attendanceOf($gone, 'g')['total']);
        $this->assertSame(1, $this->apart($gone));
        $this->assertSame([1, 1, 1, false], [$this->totals($gone)->activities, $this->totals($gone)->attendances, $this->totals($gone)->people, $this->totals($gone)->partial]);

        $back = $this->compose([$this->game('g', new People(['a', 'x'])), $this->game('other', new People(['b']))], before: $gone);

        $this->assertSame(ActivityState::Current, $this->find($back, 'g')->state);
        $this->assertSame(2, $this->totals($back)->activities);
    }

    public function test_a_source_that_does_not_answer_keeps_what_it_gave(): void
    {
        $first = $this->compose([
            $this->game('g', new People(['a', 'b'], guests: 4), new People(['dm', 'c'])),
            $this->tournament('t', new People(['a']), new People(['dm'])),
        ]);

        $after = $this->compose([$this->tournament('t', new People(['a']), new People(['dm']))], before: $first, answered: [self::EVENTS, self::TOURNAMENTS]);

        $this->assertSame(ActivityState::Kept, $this->find($after, 'g')->state);
        $this->assertSame([2, 7, 0], [$this->totals($after)->activities, $this->totals($after)->attendances, $this->apart($after)]);
        $this->assertSame(2, $this->find($after, 'g')->volunteers->count);
        // Nobody's account is kept, but the busiest activity still counts, and so do its guests
        $this->assertSame([6, 2, 4, true], [$this->totals($after)->people, $this->totals($after)->volunteers, $this->totals($after)->guestAttendances, $this->totals($after)->partial]);
    }

    public function test_something_gone_stays_gone_while_its_source_does_not_answer(): void
    {
        $gone = $this->compose([], before: $this->compose([$this->game('g', new People(['a']))]));

        $after = $this->compose([], before: $gone, answered: []);

        $this->assertSame(ActivityState::Gone, $this->find($after, 'g')->state);
    }

    public function test_when_events_cannot_be_read_their_games_stay_within_them(): void
    {
        $first = $this->compose([
            $this->event('e', new People(['a', 'b', 'x'])),
            $this->game('g1', new People(['a']), new People(['dm']), 'e'),
        ]);

        $after = $this->compose(
            [$this->game('g1', new People(['a', 'b']), new People(['dm']), 'e'), $this->game('g2', new People(['x']), new People(['c', 'y']), 'e')],
            before: $first,
            answered: [self::GAMES],
        );

        $this->assertSame(ActivityState::Kept, $this->find($after, 'e')->state);
        $this->assertSame(['e', 'e'], [$this->find($after, 'g1')->parent?->id, $this->find($after, 'g2')->parent?->id]);
        $this->assertSame([1, 3], [$this->totals($after)->activities, $this->totals($after)->attendances]);
        // Everything that has volunteers was read, and an event never says who organizes it
        $this->assertSame([3, false], [$this->find($after, 'e')->volunteers->count, $this->find($after, 'e')->volunteers->partial]);
    }

    public function test_when_events_were_never_read_their_games_stand_alone_until_they_are(): void
    {
        $game = $this->game('g', new People(['a']), event: 'e');
        $first = $this->compose([$game], answered: [self::GAMES]);

        $this->assertNull($this->find($first, 'g')->parent);
        $this->assertSame([1, 1], [$this->totals($first)->activities, $this->totals($first)->attendances]);

        $after = $this->compose([$this->event('e', new People(['a', 'x'])), $game], before: $first);

        $this->assertSame('e', $this->find($after, 'g')->parent?->id);
        $this->assertSame([1, 2], [$this->totals($after)->activities, $this->totals($after)->attendances]);
    }

    public function test_when_games_cannot_be_read_the_volunteers_of_their_event_are_at_least_those_of_the_busiest(): void
    {
        $first = $this->compose([
            $this->event('e', new People(['a', 'x'])),
            $this->game('g1', new People(['a']), new People(['dm']), 'e'),
            $this->game('g2', new People(['x']), new People(['c', 'y']), 'e'),
        ]);
        $this->assertSame([3, false], [$this->find($first, 'e')->volunteers->count, $this->find($first, 'e')->volunteers->partial]);

        $after = $this->compose([$this->event('e', new People(['a', 'x', 'y']))], before: $first, answered: [self::EVENTS]);

        // Nobody knows any more whether dm was c or y
        $this->assertSame([2, true], [$this->find($after, 'e')->volunteers->count, $this->find($after, 'e')->volunteers->partial]);
        $this->assertSame([1, 3], [$this->totals($after)->activities, $this->totals($after)->attendances]);
        $this->assertSame('e', $this->find($after, 'g1')->parent?->id);
    }

    public function test_whoever_ran_something_that_no_longer_counts_is_not_a_volunteer_of_the_event(): void
    {
        $event = $this->event('e', new People(['a', 'x']));
        $five = $this->game('g', new People(['a']), new People(['p', 'q', 'r', 's', 't']), 'e');
        $first = $this->compose([$event, $five, $this->tournament('cup', new People(['x']), new People(['dm', 'c']), 'e')]);
        $this->assertSame(7, $this->find($first, 'e')->volunteers->count);

        // The tournament cannot be read and the game with five directors is cancelled
        $after = $this->compose([$event], before: $first, answered: [self::EVENTS, self::GAMES]);
        $this->assertSame([2, 2], [$this->find($after, 'cup')->volunteers->count, $this->totals($after)->volunteers]);
        $this->assertSame('cup', $this->find($after, 'e')->parent?->id);

        $withGame = $this->compose([$event, $five]);
        $this->assertSame(5, $this->find($withGame, 'e')->volunteers->count);

        // The events cannot be read, and the game goes from five to one
        $one = $this->compose([$this->game('g', new People(['a']), new People(['p']), 'e')], before: $withGame, answered: [self::GAMES]);
        $this->assertSame([1, 1], [$this->find($one, 'e')->volunteers->count, $this->totals($one)->volunteers]);

        // The events cannot be read, and the game is cancelled
        $none = $this->compose([], before: $withGame, answered: [self::GAMES]);
        $this->assertNull($this->find($none, 'e')->volunteers->count);
        $this->assertNull($this->totals($none)->volunteers);
    }

    /**
     * 22 attendances would become 16, and nobody would know that six were missing
     */
    public function test_an_event_with_fewer_people_keeps_its_figure_while_a_module_that_could_tell_them_does_not_run(): void
    {
        $first = $this->compose([$this->event('e', new People(['a', 'b', 'x'], guests: 1))]);

        foreach ([$this->event('e', new People(['a'])), $this->event('e', null, otherwise: AttendanceNotice::NobodyFound)] as $less) {
            $after = $this->compose([$less], before: $first, modules: ['event-registrations']);
            $this->assertSame(['total' => 4, 'members' => 2, 'nonMembers' => 2, 'noData' => 0], $this->attendanceOf($after, 'e'));
            $this->assertSame([AttendanceNotice::ModuleMissing, ['event-registrations', 'game-tables']], [$this->find($after, 'e')->attendance->notice, $this->find($after, 'e')->attendance->modules]);
            $this->assertSame([4, 3, true], [$this->totals($after)->attendances, $this->totals($after)->people, $this->totals($after)->partial]);

            // Still off, it stays; back on, it is read again
            $this->assertSame(4, $this->attendanceOf($this->compose([$less], before: $after, modules: ['event-registrations']), 'e')['total']);
            $back = $this->compose([$this->event('e', new People(['a', 'b']))], before: $after);
            $this->assertSame([2, null], [$this->attendanceOf($back, 'e')['total'], $this->find($back, 'e')->attendance->notice]);
        }
    }

    /**
     * A module off for good, which may never have told anybody of this event, does not freeze it
     */
    public function test_an_event_with_as_many_people_or_more_is_read_again_although_a_module_does_not_run(): void
    {
        $first = $this->compose([$this->event('e', new People(['a', 'b'], guests: 1))]);

        foreach ([3 => new People(['a', 'x'], unidentified: 1), 4 => new People(['a', 'b', 'x'], guests: 1)] as $total => $people) {
            $after = $this->compose([$this->event('e', $people)], before: $first, modules: ['event-registrations']);
            $attendance = $this->find($after, 'e')->attendance;
            $this->assertSame([$total, null, ['event-registrations']], [$attendance->total, $attendance->notice, $attendance->modules]);
            $this->assertFalse($this->totals($after)->partial);

            // From then on whoever withdraws is seen
            $fewer = $this->compose([$this->event('e', new People(['a']))], before: $after, modules: ['event-registrations']);
            $this->assertSame([1, null], [$this->attendanceOf($fewer, 'e')['total'], $this->find($fewer, 'e')->attendance->notice]);
        }
    }

    public function test_a_module_that_was_already_off_or_comes_in_later_freezes_nothing(): void
    {
        $first = $this->compose([$this->event('e', new People(['a']))], modules: ['event-registrations']);

        foreach ([['event-registrations'], ['event-registrations', 'game-tables']] as $modules) {
            $after = $this->compose([$this->event('e', new People(['a', 'b']))], before: $first, modules: $modules);
            $this->assertSame([2, null], [$this->attendanceOf($after, 'e')['total'], $this->find($after, 'e')->attendance->notice]);
        }
    }

    public function test_when_the_event_goes_what_it_held_stands_alone(): void
    {
        $game = $this->game('g', new People(['a']), event: 'e');
        $first = $this->compose([$this->event('e', new People(['a', 'b'])), $game]);

        $after = $this->compose([$game], before: $first);

        $this->assertSame(ActivityState::Gone, $this->find($after, 'e')->state);
        $this->assertNull($this->find($after, 'g')->parent);
        $this->assertSame([1, 1], [$this->totals($after)->activities, $this->totals($after)->attendances]);
    }

    public function test_a_tournament_becomes_part_of_its_event_when_there_are_games_and_back(): void
    {
        $tournament = $this->tournament('t', new People(['a']), null, 'e');
        $event = $this->event('e', new People(['a', 'x']));
        $alone = $this->compose([$event, $tournament]);
        $this->assertSame([1, 1], [$this->totals($alone)->activities, $this->totals($alone)->attendances]);

        $within = $this->compose([$event, $tournament, $this->game('g', new People(['x']), event: 'e')], before: $alone);
        $this->assertSame('e', $this->find($within, 't')->parent?->id);
        $this->assertNull($this->find($within, 'e')->parent);
        $this->assertSame([1, 2], [$this->totals($within)->activities, $this->totals($within)->attendances]);

        $again = $this->compose([$event, $tournament], before: $within);
        $this->assertSame('t', $this->find($again, 'e')->parent?->id);
        $this->assertSame([1, 1], [$this->totals($again)->activities, $this->totals($again)->attendances]);
    }

    public function test_an_event_whose_attendance_cannot_be_read_now_keeps_the_figure_and_says_so(): void
    {
        $first = $this->compose([$this->event('e', new People(['a', 'x']))]);
        $book = $this->membership();
        // Whoever was a member is another answer now: the figure of before is not mixed with it
        $book->write('2026-03-14', ['a' => AssociationMembershipStatus::NotMember]);

        $after = $this->compose([$this->event('e', null, otherwise: AttendanceNotice::Unreadable), $this->game('g', new People(['b', 'c', 'y']))], before: $first, membership: $book);

        $this->assertSame(['total' => 2, 'members' => 1, 'nonMembers' => 1, 'noData' => 0], $this->attendanceOf($after, 'e'));
        $this->assertSame(AttendanceNotice::Earlier, $this->find($after, 'e')->attendance->notice);
        // Nobody knows who a and x were any more, so they are not added to the three of the game
        $this->assertSame([5, 3, true], [$this->totals($after)->attendances, $this->totals($after)->people, $this->totals($after)->partial]);

        $read = $this->compose([$this->event('e', null)], before: $after);
        $this->assertNull($this->attendanceOf($read, 'e')['total'], 'Read with nobody is an answer');
    }

    public function test_an_activity_put_off_to_a_day_to_come_does_not_count_yet(): void
    {
        $first = $this->compose([$this->game('g', new People(['a']))]);

        $after = $this->compose([], [$this->facts(self::GAMES, 'g', PeriodActivityKind::GameSession, '2026-11-01')], $first);

        $this->assertSame(ActivityState::Upcoming, $this->find($after, 'g')->state);
        $this->assertSame([0, 1, 1], [$this->totals($after)->activities, $after->upcoming, $this->apart($after)]);
    }

    public function test_an_activity_out_of_a_shorter_period_does_not_count_whoever_answers(): void
    {
        $first = $this->compose([$this->game('g', new People(['a']), day: '2026-05-20')]);

        foreach ([[self::GAMES], []] as $answered) {
            $shorter = $this->compose([], before: $first, answered: $answered, until: '2026-05-01');
            $this->assertSame(ActivityState::OutOfPeriod, $this->find($shorter, 'g')->state);
            $this->assertSame([0, 1], [$this->totals($shorter)->activities, $this->apart($shorter)]);
        }
    }

    public function test_something_gone_does_not_count_again_because_the_period_changes(): void
    {
        $gone = $this->compose([], before: $this->compose([$this->game('g', new People(['a']), day: '2026-05-20')]));

        foreach ([[self::GAMES], []] as $answered) {
            $out = $this->compose([], before: $gone, answered: $answered, until: '2026-05-01');
            $this->assertSame([0, 1], [$this->totals($out)->activities, $this->apart($out)]);

            $in = $this->compose([], before: $out, answered: []);
            $this->assertSame(ActivityState::Gone, $this->find($in, 'g')->state);
            $this->assertSame(0, $this->totals($in)->activities);
        }
    }

    public function test_something_out_of_the_period_that_comes_back_counts_although_its_source_fails(): void
    {
        $out = $this->compose([], before: $this->compose([$this->game('g', new People(['a']), day: '2026-05-20')]), until: '2026-05-01');

        $this->assertSame(ActivityState::Kept, $this->find($this->compose([], before: $out, answered: []), 'g')->state);
    }

    public function test_a_game_that_becomes_a_session_is_not_counted_twice_when_its_old_source_fails(): void
    {
        $first = $this->compose([$this->game('g', new People(['a', 'x'])), $this->game('other', new People(['b']))]);

        $after = $this->compose([$this->campaignSession('g', new People(['a', 'x']), 'c1')], before: $first, answered: [self::SESSIONS]);

        $states = [];
        foreach ($after->activities as $activity) {
            $states[$activity->facts->key->value()] = $activity->state;
        }
        $this->assertEquals([self::SESSIONS.' g' => ActivityState::Current, self::GAMES.' g' => ActivityState::Gone, self::GAMES.' other' => ActivityState::Kept], $states);
        $this->assertSame([2, 3], [$this->totals($after)->activities, $this->totals($after)->attendances]);
    }

    public function test_the_players_of_a_campaign_are_not_kept_for_other_sessions(): void
    {
        $first = $this->compose([$this->campaignSession('s1', new People(['a', 'x']), 'c1'), $this->campaignSession('s2', new People(['b']), 'c1', day: '2026-05-20')]);
        $this->assertSame(3, $first->campaigns[0]->players);

        $after = $this->compose([], before: $first, answered: [], until: '2026-05-01');

        // The two of the session that stays are still true
        $this->assertSame([1, 2, null, null], [$after->campaigns[0]->sessions, $after->campaigns[0]->players, $after->campaigns[0]->members, $after->campaigns[0]->guestAttendances]);
    }

    public function test_a_campaign_that_cannot_be_read_keeps_its_players(): void
    {
        $first = $this->compose([$this->campaignSession('s', new People(['a', 'x']), 'c1')]);

        $after = $this->compose([], before: $first, answered: [self::EVENTS]);

        $this->assertSame([1, 2, 1, 1, true], [$after->campaigns[0]->sessions, $after->campaigns[0]->players, $after->campaigns[0]->members, $after->campaigns[0]->nonMembers, $after->campaigns[0]->partial]);

        $this->assertSame([], $this->compose([], before: $after)->campaigns);
    }

    /**
     * Free text of whoever wrote the activity, and it may be somebody's home. The title is what tells the board
     * which one it is, and a campaign has nobody else to say its name.
     */
    public function test_what_the_web_no_longer_gives_loses_its_place_and_keeps_its_title(): void
    {
        $first = $this->compose([$this->at('Casa de Ana', $this->campaignSession('s', new People(['a']), 'c1')), $this->event('e', null)]);
        $this->assertSame('Casa de Ana', $this->find($first, 's')->facts->place);

        $facts = $this->find($this->compose([$this->event('e', null)], before: $first), 's')->facts;

        $this->assertSame([null, 'S', 'Campaña c1'], [$facts->place, $facts->title, $facts->campaignTitle]);
    }

    public function test_what_the_web_gives_as_something_else_loses_its_place_too(): void
    {
        $first = $this->compose([$this->at('Casa de Ana', $this->game('g', new People(['a'])))]);

        // Whether or not the source it had answers
        foreach ([[self::SESSIONS], [self::SESSIONS, self::GAMES]] as $answered) {
            $after = $this->compose([$this->at('Casa de Ana', $this->campaignSession('g', new People(['a']), 'c1'))], before: $first, answered: $answered);

            $this->assertSame([self::GAMES => null, self::SESSIONS => 'Casa de Ana'], $this->places($after));
        }
    }

    /**
     * Nobody said that it is gone, or somebody wants it
     */
    public function test_nothing_else_loses_its_place(): void
    {
        $game = $this->at('Casa de Ana', $this->game('g', new People(['a']), day: '2026-05-20'));
        $first = $this->compose([$game]);
        $put = $this->facts(self::GAMES, 'g', PeriodActivityKind::GameSession, '2026-11-01');
        $kept = [self::GAMES.' g' => new BoardReview(isKept: true)];

        foreach ([
            'not read' => [ActivityState::Kept, $this->compose([], before: $first, answered: [self::EVENTS])],
            'put off' => [ActivityState::Upcoming, $this->compose([], [$put], $first)],
            'out of the period' => [ActivityState::OutOfPeriod, $this->compose([], before: $first, until: '2026-05-01')],
            'kept by the board' => [ActivityState::Gone, $this->compose([], before: $first, reviews: $kept)],
            'kept, and something else for a while' => [ActivityState::Gone, $this->compose([$this->campaignSession('g', new People(['a']), 'c1')], before: $first, reviews: $kept)],
        ] as $why => [$state, $after]) {
            $old = array_find($after->activities, static fn (ReportActivity $activity): bool => $activity->facts->key->source === self::GAMES);
            $this->assertSame([$state, 'Casa de Ana'], [$old?->state, $old?->facts->place], $why);
            $this->assertSame([], $after->forgotten, $why);
        }
    }

    /**
     * As it was left by a version that forgot nothing, or let go since it was generated
     */
    public function test_one_that_was_already_gone_keeps_its_place_until_its_source_answers(): void
    {
        $kept = $this->compose([], before: $this->compose([$this->at('Casa de Ana', $this->game('g', new People(['a'])))]), reviews: [self::GAMES.' g' => new BoardReview(isKept: true)]);

        $failed = $this->compose([], before: $kept, answered: []);
        $this->assertSame([ActivityState::Gone, 'Casa de Ana'], [$this->find($failed, 'g')->state, $this->find($failed, 'g')->facts->place]);

        // Nor what its source is not asked about: it answers of other days
        $shorter = $this->compose([], before: $this->compose([], before: $this->compose([$this->at('Casa de Ana', $this->game('g', new People(['a']), day: '2026-05-20'))]), reviews: [self::GAMES.' g' => new BoardReview(isKept: true)]), until: '2026-05-01');
        $this->assertSame([ActivityState::Gone, 'Casa de Ana'], [$this->find($shorter, 'g')->state, $this->find($shorter, 'g')->facts->place]);

        $this->assertNull($this->find($this->compose([], before: $failed), 'g')->facts->place);
    }

    public function test_what_was_added_by_hand_never_loses_its_place(): void
    {
        $byHand = new ReportActivity($this->facts(ActivityKey::BY_HAND, 'talk', PeriodActivityKind::Event, '2026-03-14', place: 'Biblioteca'), ActivityState::Current, AttendanceFigures::unknown(AttendanceNotice::NotKnown), new VolunteerFigures(null));
        $before = new Draft([$byHand], [], [], [], 0);

        foreach (['2027-01-01', '2026-02-01'] as $until) {
            $this->assertSame('Biblioteca', $this->find($this->compose([], before: $before, until: $until), 'talk')->facts->place);
        }
    }

    /**
     * What the board wrote is its own. Next to it goes what the web said then, which is another copy.
     */
    public function test_what_the_web_said_when_it_was_corrected_goes_with_the_place(): void
    {
        $first = $this->compose([$this->at('Casa de Ana', $this->game('g', new People(['a'])))]);
        $review = new BoardReview()->corrected(new Corrections(title: 'Otra', place: 'Un local', volunteers: 3), true, true, $this->find($first, 'g'));
        $reviews = [self::GAMES.' g' => $review];
        $this->assertSame(['title' => 'G', 'place' => 'Casa de Ana', 'volunteers' => null], $review->seen);

        $after = $this->compose([], before: $first, reviews: $reviews);

        $this->assertEquals([self::GAMES.' g' => new BoardReview($review->corrections, seen: ['volunteers' => null], revision: $review->revision)], $after->forgotten);
        $this->assertSame('Un local', $this->reviewed($after, $after->forgotten)->activities[self::GAMES.' g']->facts->place);
        // There is nothing left to forget the next time
        $this->assertSame([], $this->compose([], before: $after, reviews: $after->forgotten)->forgotten);

        // Nobody knows any more whether the web says the same as then, so it is not told that it changed
        $back = $this->compose([$this->at('Casa de Ana', $this->game('g', new People(['a'])))], before: $after, reviews: $after->forgotten);
        $this->assertSame([], $after->forgotten[self::GAMES.' g']->changedOnTheWeb($this->find($back, 'g')));
    }

    /**
     * @return array<string, string|null> by source
     */
    private function places(Draft $draft): array
    {
        $places = [];
        foreach ($draft->activities as $activity) {
            $places[$activity->facts->key->source] = $activity->facts->place;
        }

        ksort($places);

        return array_reverse($places);
    }

    private function at(string $place, ReadActivity $activity): ReadActivity
    {
        return $activity->withFacts($activity->facts->correctedWith(new Corrections(place: $place)));
    }
}
