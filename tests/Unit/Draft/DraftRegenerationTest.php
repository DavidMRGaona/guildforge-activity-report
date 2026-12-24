<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit\Draft;

use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\PeriodActivities\PeriodActivityKind;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\AttendanceNotice;
use Modules\ActivityReport\Domain\Draft\People;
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
        $this->assertSame([2, 3], [$after->totals->activities, $after->totals->attendances]);
    }

    public function test_what_the_web_no_longer_gives_is_marked_and_comes_back(): void
    {
        $first = $this->compose([$this->game('g', new People(['a']), new People(['dm'])), $this->game('other', new People(['b']))]);

        $gone = $this->compose([$this->game('other', new People(['b']))], before: $first);

        $this->assertSame(ActivityState::Gone, $this->find($gone, 'g')->state);
        $this->assertSame(1, $this->attendanceOf($gone, 'g')['total']);
        $this->assertSame(1, $gone->totals->apart);
        $this->assertSame([1, 1, 1, false], [$gone->totals->activities, $gone->totals->attendances, $gone->totals->people, $gone->totals->partial]);

        $back = $this->compose([$this->game('g', new People(['a', 'x'])), $this->game('other', new People(['b']))], before: $gone);

        $this->assertSame(ActivityState::Current, $this->find($back, 'g')->state);
        $this->assertSame(2, $back->totals->activities);
    }

    public function test_a_source_that_does_not_answer_keeps_what_it_gave(): void
    {
        $first = $this->compose([
            $this->game('g', new People(['a', 'b'], guests: 4), new People(['dm', 'c'])),
            $this->tournament('t', new People(['a']), new People(['dm'])),
        ]);

        $after = $this->compose([$this->tournament('t', new People(['a']), new People(['dm']))], before: $first, answered: [self::EVENTS, self::TOURNAMENTS]);

        $this->assertSame(ActivityState::Kept, $this->find($after, 'g')->state);
        $this->assertSame([2, 7, 0], [$after->totals->activities, $after->totals->attendances, $after->totals->apart]);
        $this->assertSame(2, $this->find($after, 'g')->volunteers->count);
        // Nobody's account is kept, but the busiest activity still counts, and so do its guests
        $this->assertSame([6, 2, 4, true], [$after->totals->people, $after->totals->volunteers, $after->totals->guestAttendances, $after->totals->partial]);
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
        $this->assertSame([1, 3], [$after->totals->activities, $after->totals->attendances]);
        $this->assertSame([3, true], [$this->find($after, 'e')->volunteers->count, $this->find($after, 'e')->volunteers->partial]);
    }

    public function test_when_events_were_never_read_their_games_stand_alone_until_they_are(): void
    {
        $game = $this->game('g', new People(['a']), event: 'e');
        $first = $this->compose([$game], answered: [self::GAMES]);

        $this->assertNull($this->find($first, 'g')->parent);
        $this->assertSame([1, 1], [$first->totals->activities, $first->totals->attendances]);

        $after = $this->compose([$this->event('e', new People(['a', 'x'])), $game], before: $first);

        $this->assertSame('e', $this->find($after, 'g')->parent?->id);
        $this->assertSame([1, 2], [$after->totals->activities, $after->totals->attendances]);
    }

    public function test_when_games_cannot_be_read_their_event_keeps_its_volunteers(): void
    {
        $first = $this->compose([
            $this->event('e', new People(['a', 'x'])),
            $this->game('g1', new People(['a']), new People(['dm']), 'e'),
            $this->game('g2', new People(['x']), new People(['c']), 'e'),
        ]);

        $after = $this->compose([$this->event('e', new People(['a', 'x', 'y']))], before: $first, answered: [self::EVENTS]);

        $this->assertSame([2, true], [$this->find($after, 'e')->volunteers->count, $this->find($after, 'e')->volunteers->partial]);
        $this->assertSame([1, 3], [$after->totals->activities, $after->totals->attendances]);
        $this->assertSame('e', $this->find($after, 'g1')->parent?->id);
    }

    public function test_when_the_event_goes_what_it_held_stands_alone(): void
    {
        $game = $this->game('g', new People(['a']), event: 'e');
        $first = $this->compose([$this->event('e', new People(['a', 'b'])), $game]);

        $after = $this->compose([$game], before: $first);

        $this->assertSame(ActivityState::Gone, $this->find($after, 'e')->state);
        $this->assertNull($this->find($after, 'g')->parent);
        $this->assertSame([1, 1], [$after->totals->activities, $after->totals->attendances]);
    }

    public function test_a_tournament_becomes_part_of_its_event_when_there_are_games_and_back(): void
    {
        $tournament = $this->tournament('t', new People(['a']), null, 'e');
        $event = $this->event('e', new People(['a', 'x']));
        $alone = $this->compose([$event, $tournament]);
        $this->assertSame([1, 1], [$alone->totals->activities, $alone->totals->attendances]);

        $within = $this->compose([$event, $tournament, $this->game('g', new People(['x']), event: 'e')], before: $alone);
        $this->assertSame('e', $this->find($within, 't')->parent?->id);
        $this->assertNull($this->find($within, 'e')->parent);
        $this->assertSame([1, 2], [$within->totals->activities, $within->totals->attendances]);

        $again = $this->compose([$event, $tournament], before: $within);
        $this->assertSame('t', $this->find($again, 'e')->parent?->id);
        $this->assertSame([1, 1], [$again->totals->activities, $again->totals->attendances]);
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
        $this->assertSame([5, 3, true], [$after->totals->attendances, $after->totals->people, $after->totals->partial]);

        $read = $this->compose([$this->event('e', null)], before: $after);
        $this->assertNull($this->attendanceOf($read, 'e')['total'], 'Read with nobody is an answer');
    }

    public function test_an_activity_put_off_to_a_day_to_come_does_not_count_yet(): void
    {
        $first = $this->compose([$this->game('g', new People(['a']))]);

        $after = $this->compose([], [$this->facts(self::GAMES, 'g', PeriodActivityKind::GameSession, '2026-11-01')], $first);

        $this->assertSame(ActivityState::Upcoming, $this->find($after, 'g')->state);
        $this->assertSame([0, 1, 1], [$after->totals->activities, $after->totals->upcoming, $after->totals->apart]);
    }

    public function test_an_activity_out_of_a_shorter_period_does_not_count_whoever_answers(): void
    {
        $first = $this->compose([$this->game('g', new People(['a']), day: '2026-05-20')]);

        foreach ([[self::GAMES], []] as $answered) {
            $shorter = $this->compose([], before: $first, answered: $answered, until: '2026-05-01');
            $this->assertSame(ActivityState::OutOfPeriod, $this->find($shorter, 'g')->state);
            $this->assertSame([0, 1], [$shorter->totals->activities, $shorter->totals->apart]);
        }
    }

    public function test_a_campaign_that_cannot_be_read_keeps_its_players(): void
    {
        $first = $this->compose([$this->campaignSession('s', new People(['a', 'x']), 'c1')]);

        $after = $this->compose([], before: $first, answered: [self::EVENTS]);

        $this->assertSame([1, 2, 1, 1, true], [$after->campaigns[0]->sessions, $after->campaigns[0]->players, $after->campaigns[0]->members, $after->campaigns[0]->nonMembers, $after->campaigns[0]->partial]);

        $this->assertSame([], $this->compose([], before: $after)->campaigns);
    }
}
