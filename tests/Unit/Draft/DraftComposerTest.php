<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit\Draft;

use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\PeriodActivities\AttendanceBasis;
use App\Domain\PeriodActivities\PeriodActivityKind;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\AttendanceNotice;
use Modules\ActivityReport\Domain\Draft\MembershipBook;
use Modules\ActivityReport\Domain\Draft\People;
use Modules\ActivityReport\Domain\Draft\ReadActivity;
use Modules\ActivityReport\Tests\Support\BuildsWebActivities;
use PHPUnit\Framework\TestCase;

/**
 * What a report says of what the web answers the first time it is generated
 */
final class DraftComposerTest extends TestCase
{
    use BuildsWebActivities;

    public function test_members_guests_and_people_nobody_can_identify_are_told_apart(): void
    {
        $draft = $this->compose([$this->game('g', new People(['a', 'b', 'x', 'stranger'], guests: 2, unidentified: 1))]);

        $this->assertSame(['total' => 7, 'members' => 2, 'nonMembers' => 3, 'noData' => 2], $this->attendanceOf($draft, 'g'));
        $this->assertSame([1, 7, 2, 3, 2], [$this->totals($draft)->activities, $this->totals($draft)->attendances, $this->totals($draft)->members, $this->totals($draft)->nonMembers, $this->totals($draft)->noData]);
    }

    public function test_somebody_is_a_member_or_not_on_the_day_of_each_activity(): void
    {
        $book = new MembershipBook;
        $book->write('2026-03-14', ['a' => AssociationMembershipStatus::NotMember]);
        $book->write('2026-04-10', ['a' => AssociationMembershipStatus::Member]);

        $draft = $this->compose([$this->game('before', new People(['a'])), $this->game('after', new People(['a']), day: '2026-04-10')], membership: $book);

        $this->assertSame(0, $this->attendanceOf($draft, 'before')['members']);
        $this->assertSame(1, $this->attendanceOf($draft, 'after')['members']);
        $this->assertSame(1, $this->totals($draft)->people);
    }

    public function test_what_an_event_holds_goes_within_it_and_adds_no_attendance(): void
    {
        $draft = $this->compose([
            $this->event('e', new People(['a', 'b', 'x', 'dm'], guests: 1)),
            $this->game('g1', new People(['a', 'b']), new People(['dm']), 'e'),
            $this->game('g2', new People(['x'], guests: 1), new People(['dm']), 'e'),
            $this->campaignSession('s', new People(['a']), 'c1', 'e'),
        ]);

        $this->assertSame('e', $this->find($draft, 'g1')->parent?->id);
        $this->assertSame('e', $this->find($draft, 's')->parent?->id);
        $this->assertNull($this->find($draft, 'e')->parent);
        // Four accounts: the guest may be one of them
        $this->assertSame([1, 5, 4], [$this->totals($draft)->activities, $this->totals($draft)->attendances, $this->totals($draft)->people]);
        // Whoever ran both is one volunteer, and stays among the attendees
        $this->assertSame(1, $this->find($draft, 'e')->volunteers->count);
        $this->assertSame(1, $this->totals($draft)->volunteers);
    }

    public function test_what_an_event_out_of_the_report_holds_stands_on_its_own(): void
    {
        $draft = $this->compose([$this->game('g', new People(['a']), event: 'draft-event')]);

        $this->assertNull($this->find($draft, 'g')->parent);
        $this->assertSame([1, 1], [$this->totals($draft)->activities, $this->totals($draft)->attendances]);
    }

    public function test_a_tournament_alone_in_its_event_is_the_activity(): void
    {
        $draft = $this->compose([
            $this->event('e', new People(['a', 'b', 'x'])),
            $this->tournament('t', new People(['a', 'b']), new People(['c']), 'e'),
        ]);

        $this->assertSame('t', $this->find($draft, 'e')->parent?->id);
        $this->assertNull($this->find($draft, 't')->parent);
        $this->assertSame([1, 2, 2], [$this->totals($draft)->activities, $this->totals($draft)->attendances, $this->totals($draft)->people]);
        $this->assertSame(1, $this->find($draft, 't')->volunteers->count);
        // The place and the price are the event's: the tournament does not know them
        $this->assertSame(['Local', 500, 700], [$this->find($draft, 't')->facts->place, $this->find($draft, 't')->facts->memberCents, $this->find($draft, 't')->facts->nonMemberCents]);
    }

    public function test_a_tournament_with_games_in_its_event_goes_within_the_event(): void
    {
        $draft = $this->compose([
            $this->event('e', new People(['a', 'b', 'x'])),
            $this->tournament('t', new People(['a', 'b']), new People(['c', 'dm']), 'e'),
            $this->game('g', new People(['x']), new People(['dm']), 'e'),
        ]);

        $this->assertSame('e', $this->find($draft, 't')->parent?->id);
        $this->assertSame([1, 3], [$this->totals($draft)->activities, $this->totals($draft)->attendances]);
        $this->assertSame(2, $this->find($draft, 'e')->volunteers->count);
        $this->assertSame(2, $this->totals($draft)->volunteers);
    }

    public function test_two_tournaments_of_an_event_go_within_it(): void
    {
        $draft = $this->compose([
            $this->event('e', new People(['a', 'b'])),
            $this->tournament('t1', new People(['a']), null, 'e'),
            $this->tournament('t2', new People(['b']), null, 'e'),
        ]);

        $this->assertSame(['e', 'e'], [$this->find($draft, 't1')->parent?->id, $this->find($draft, 't2')->parent?->id]);
        $this->assertSame(1, $this->totals($draft)->activities);
    }

    public function test_an_unknown_attendance_is_never_a_zero(): void
    {
        $draft = $this->compose([
            $this->event('nobody', null),
            $this->event('unreadable', null, otherwise: AttendanceNotice::Unreadable),
            $this->game('g', new People(['a'])),
        ]);

        $this->assertSame(['total' => null, 'members' => null, 'nonMembers' => null, 'noData' => null], $this->attendanceOf($draft, 'nobody'));
        $this->assertSame(AttendanceNotice::NobodyRecorded, $this->find($draft, 'nobody')->attendance->notice);
        $this->assertSame(AttendanceNotice::Unreadable, $this->find($draft, 'unreadable')->attendance->notice);
        $this->assertSame(AttendanceBasis::Unknown, $this->find($draft, 'unreadable')->attendance->basis);
        $this->assertSame([3, 1, 2], [$this->totals($draft)->activities, $this->totals($draft)->attendances, $this->totals($draft)->withoutAttendance]);
    }

    public function test_when_no_attendance_is_known_neither_are_the_totals(): void
    {
        $totals = $this->totals($this->compose([$this->event('e', null)]));

        $this->assertSame([1, null, null, null, null, null, 1], [$totals->activities, $totals->attendances, $totals->members, $totals->nonMembers, $totals->noData, $totals->people, $totals->withoutAttendance]);
        $this->assertSame([null, 1], [$totals->volunteers, $totals->withoutVolunteers]);
    }

    public function test_a_period_with_nothing_has_known_zeros(): void
    {
        $draft = $this->compose([]);
        $totals = $this->totals($draft);

        $this->assertSame([0, 0, 0, 0, 0, 0, 0, false], [$totals->activities, $totals->attendances, $totals->members, $totals->people, $totals->volunteers, $totals->withoutAttendance, $draft->upcoming, $totals->partial]);
    }

    public function test_the_different_people_are_the_larger_of_the_accounts_and_the_busiest_activity(): void
    {
        $games = [
            $this->game('g1', new People(['a', 'b'], guests: 3), new People(['dm'])),
            $this->game('g2', new People(['a', 'x'], guests: 2, unidentified: 2), new People(['dm', 'c'], guests: 1)),
        ];

        $busiest = $this->totals($this->compose($games));
        // Three accounts, and six people in the second game
        $this->assertSame([11, 6], [$busiest->attendances, $busiest->people]);
        // The two nobody can identify are no data, not people without an account
        $this->assertSame([5, 2], [$busiest->guestAttendances, $busiest->noData]);
        $this->assertSame([3, 1], [$busiest->volunteers, $busiest->guestVolunteers]);

        $accounts = $this->totals($this->compose([...$games, $this->game('g3', new People(['c', 'd', 'e'])), $this->game('g4', new People(['f', 'h', 'i']))]));
        $this->assertSame([17, 9, 5], [$accounts->attendances, $accounts->people, $accounts->guestAttendances]);
    }

    /**
     * She came as a guest and opened an account later: one person, never two
     */
    public function test_a_guest_who_later_has_an_account_is_not_counted_twice(): void
    {
        $totals = $this->totals($this->compose([
            $this->game('january', new People(guests: 1), new People(guests: 1)),
            $this->game('march', new People(['a']), new People(['a']), day: '2026-04-10'),
        ]));

        $this->assertSame([2, 1, 1], [$totals->attendances, $totals->people, $totals->guestAttendances]);
        $this->assertSame([1, 1], [$totals->volunteers, $totals->guestVolunteers]);
    }

    /**
     * The same guest at ten games: one person and ten attendances
     */
    public function test_a_guest_who_comes_ten_times_is_not_ten_people(): void
    {
        $totals = $this->totals($this->compose(array_map(fn (int $game): ReadActivity => $this->game("g{$game}", new People(guests: 1), new People(guests: 1)), range(1, 10))));

        $this->assertSame([10, 1, 10], [$totals->attendances, $totals->people, $totals->guestAttendances]);
        $this->assertSame([1, 10], [$totals->volunteers, $totals->guestVolunteers]);
    }

    /**
     * Four people at four tables. Once their addresses are erased the contract gives one per table each
     * of them sat at, so the total goes up and the least people does not
     */
    public function test_a_guest_at_several_games_of_an_event_is_one_person_before_and_after_their_data_is_erased(): void
    {
        $games = array_map(fn (int $game): ReadActivity => $this->game("g{$game}", new People(guests: $game === 1 ? 4 : 2), null, 'e'), range(1, 4));

        $before = $this->compose([$this->event('e', new People(guests: 4)), ...$games]);
        $this->assertSame([4, 4], [$this->totals($before)->attendances, $this->totals($before)->people]);

        $erased = array_map(fn (int $game): ReadActivity => $this->game("g{$game}", new People(unidentified: $game === 1 ? 4 : 2), null, 'e'), range(1, 4));
        $after = $this->compose([$this->event('e', new People(unidentified: 10)), ...$erased], before: $before);
        $this->assertSame([10, 4], [$this->totals($after)->attendances, $this->totals($after)->people]);
        $this->assertSame([10, 4], [$this->find($after, 'e')->attendance->unidentified, $this->find($after, 'e')->attendance->leastPeople]);

        // The figure kept from then on is the safe one, not the total
        $kept = $this->compose($erased, before: $after, answered: [self::GAMES]);
        $this->assertSame([10, 4], [$this->totals($kept)->attendances, $this->totals($kept)->people]);
    }

    public function test_a_guest_of_one_game_with_an_account_in_another_is_one_person_of_the_event(): void
    {
        $draft = $this->compose([
            $this->event('e', new People(['a'], guests: 1)),
            $this->game('g1', new People(guests: 1), null, 'e'),
            $this->game('g2', new People(['a']), null, 'e'),
        ]);

        $this->assertSame([2, 1], [$this->totals($draft)->attendances, $this->totals($draft)->people]);
    }

    public function test_the_least_people_of_an_event_is_never_more_than_its_attendees(): void
    {
        $draft = $this->compose([$this->event('e', new People(['a'])), $this->game('g', new People(guests: 5), null, 'e')]);

        $this->assertSame([1, 1], [$this->totals($draft)->attendances, $this->totals($draft)->people]);
    }

    public function test_an_event_nobody_is_known_to_run_is_not_known(): void
    {
        $draft = $this->compose([
            $this->event('e', new People(['a'])),
            $this->game('g', new People(['a']), new People, 'e'),
            $this->event('cup', new People(['a'])),
            $this->tournament('t', new People(['a']), new People, 'cup'),
        ]);

        $this->assertNull($this->find($draft, 'e')->volunteers->count);
        $this->assertSame(0, $this->find($draft, 'g')->volunteers->count);
        $this->assertNull($this->find($draft, 't')->volunteers->count);
        $this->assertSame([null, 2], [$this->totals($draft)->volunteers, $this->totals($draft)->withoutVolunteers]);
    }

    public function test_checked_attendance_and_registrations_together_are_said(): void
    {
        $game = $this->game('g', new People(['a']));

        $this->assertTrue($this->totals($this->compose([$game, $this->event('e', new People(['a']))]))->mixed);
        $this->assertFalse($this->totals($this->compose([$game, $this->event('e', null)]))->mixed);
        // The one within adds nothing
        $this->assertFalse($this->totals($this->compose([$this->game('g', new People(['a']), event: 'e'), $this->event('e', new People(['a']))]))->mixed);
    }

    public function test_the_guests_that_ran_the_games_of_an_event_are_counted_once_each_time(): void
    {
        $draft = $this->compose([
            $this->event('e', new People(['a'])),
            $this->game('g1', new People(['a']), new People(['dm'], guests: 1), 'e'),
            $this->game('g2', new People(['a']), new People(guests: 1), 'e'),
        ]);

        $this->assertSame([2, true], [$this->find($draft, 'e')->volunteers->count, $this->find($draft, 'e')->volunteers->partial]);
        $this->assertSame([2, 2], [$this->totals($draft)->volunteers, $this->totals($draft)->guestVolunteers]);
    }

    public function test_activities_still_to_come_are_only_counted(): void
    {
        $draft = $this->compose(
            [$this->event('started', new People(['a'])), $this->game('g', new People(['a']), event: 'started')],
            [
                $this->facts(self::GAMES, 'later', PeriodActivityKind::GameSession, '2026-11-01'),
                // A game of an event that already started is part of it
                $this->facts(self::GAMES, 'sunday', PeriodActivityKind::GameSession, '2026-03-15', 'started'),
                // An event and what it holds are one activity
                $this->facts(self::EVENTS, 'autumn', PeriodActivityKind::Event, '2026-11-01'),
                $this->facts(self::TOURNAMENTS, 'cup', PeriodActivityKind::Tournament, '2026-11-01', 'autumn'),
            ],
        );

        $this->assertSame([1, 1, 2], [$this->totals($draft)->activities, $this->totals($draft)->attendances, $draft->upcoming]);
        $this->assertCount(2, $draft->activities);
    }

    public function test_a_campaign_groups_its_sessions_and_its_different_players(): void
    {
        $book = $this->membership();
        // z joined between one session and the next
        $book->write('2026-03-14', ['z' => AssociationMembershipStatus::NotMember]);
        $book->write('2026-04-10', ['z' => AssociationMembershipStatus::Member]);

        $draft = $this->compose([
            $this->event('e', new People(['a', 'x'])),
            $this->campaignSession('s1', new People(['a', 'z'], guests: 1), 'c1'),
            $this->campaignSession('s2', new People(['a', 'x', 'z'], guests: 1), 'c1', day: '2026-04-10'),
            $this->campaignSession('s3', new People(['a'], unidentified: 1), 'c1', 'e'),
            $this->campaignSession('other', new People(['b']), 'c2'),
        ], membership: $book);

        // Each edition has its own
        $this->assertCount(4, $draft->campaigns);
        $campaign = $draft->campaigns[0];
        $this->assertSame(['c1', 'Campaña c1', 3, 1], [$campaign->campaignId, $campaign->title, $campaign->sessions, $campaign->sessionsInEvents]);
        // The busiest session had four people; three of them have an account, the guest came twice and
        // somebody nobody can identify once
        $this->assertSame([4, 2, 1, 0, 2, 1, true], [$campaign->players, $campaign->members, $campaign->nonMembers, $campaign->noData, $campaign->guestAttendances, $campaign->unidentifiedAttendances, $campaign->partial]);
        $this->assertSame([1, 1, false], [$draft->campaigns[1]->sessions, $draft->campaigns[1]->players, $draft->campaigns[1]->partial]);
        // Each session is an activity; the one in the event goes within it
        $this->assertSame(4, $this->totals($draft)->activities);
    }

    public function test_a_player_who_was_a_guest_first_is_one_player_of_the_campaign(): void
    {
        $campaign = $this->compose([
            $this->campaignSession('s1', new People(guests: 1), 'c1'),
            $this->campaignSession('s2', new People(guests: 1), 'c1', day: '2026-04-10'),
            $this->campaignSession('s3', new People(['a']), 'c1', day: '2026-05-20'),
        ])->campaigns[0];

        $this->assertSame([1, 1, 2, true], [$campaign->players, $campaign->members, $campaign->guestAttendances, $campaign->partial]);
    }

    public function test_volunteers_nobody_knows_are_not_a_zero(): void
    {
        $draft = $this->compose([
            $this->game('unknown', new People(['a'])),
            $this->game('nobody', new People(['a']), new People),
        ]);

        $this->assertNull($this->find($draft, 'unknown')->volunteers->count);
        $this->assertSame(0, $this->find($draft, 'nobody')->volunteers->count);
        $this->assertSame([0, 1], [$this->totals($draft)->volunteers, $this->totals($draft)->withoutVolunteers]);
    }

    public function test_everything_is_current_the_first_time(): void
    {
        $draft = $this->compose([$this->game('g', new People(['a']))]);

        $this->assertSame(ActivityState::Current, $this->find($draft, 'g')->state);
        $this->assertFalse($this->totals($draft)->partial);
    }
}
