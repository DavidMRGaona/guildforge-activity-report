<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit\Review;

use Modules\ActivityReport\Domain\Draft\ActivityKey;
use Modules\ActivityReport\Domain\Draft\Draft;
use Modules\ActivityReport\Domain\Draft\People;
use Modules\ActivityReport\Domain\Draft\ReadActivity;
use Modules\ActivityReport\Domain\Draft\ReportActivity;
use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Tests\Support\BuildsWebActivities;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the board hid with an event, or took out of an edition with it, does not come back on its own
 * because the web no longer gives the event
 */
final class HeldBackActivitiesTest extends TestCase
{
    use BuildsWebActivities;

    public function test_what_was_hidden_with_its_event_stays_hidden_when_the_event_goes(): void
    {
        $hidden = [self::EVENTS.' e' => new BoardReview(isHidden: true)];
        $after = $this->eventGone($hidden);

        foreach (['g1', 'g2', 's1'] as $game) {
            $activity = $this->activity($after, $game, $hidden);
            $this->assertSame([true, [], 'e'], [$activity->isHidden, $activity->editions, $activity->formerEvent?->id]);
            $this->assertNotInstanceOf(ActivityKey::class, $activity->parent);
        }
        $this->assertSame([0, 0, 0], [$this->totals($after, $hidden)->activities, (int) $this->totals($after, $hidden)->attendances, (int) $this->totals($after, $hidden)->people]);
        $this->assertFalse($this->find($after, 'g1')->hasEscaped);
    }

    public function test_what_was_only_for_members_with_its_event_stays_so(): void
    {
        $members = [self::EVENTS.' e' => new BoardReview(inExternal: false)];
        $after = $this->eventGone($members);

        $this->assertSame([Edition::Members], $this->activity($after, 'g1', $members)->editions);
        $this->assertSame([0, 3], [$this->totals($after, $members)->activities, $this->totals($after, $members, Edition::Members)->activities]);
    }

    public function test_once_the_event_is_shown_again_they_stand_on_their_own(): void
    {
        $after = $this->eventGone([self::EVENTS.' e' => new BoardReview(isHidden: true)]);
        $shown = [self::EVENTS.' e' => new BoardReview(revision: 2)];

        $this->assertNull($this->activity($after, 'g1', $shown)->formerEvent);
        $this->assertSame([3, 4, true], [$this->totals($after, $shown)->activities, $this->totals($after, $shown)->attendances, $this->totals($after, $shown)->outdated]);
    }

    /**
     * The event is still there and it is no longer of it, so nobody can tell: it is shown, and said
     */
    public function test_one_that_no_longer_says_its_event_is_shown_and_marked(): void
    {
        $hidden = [self::EVENTS.' e' => new BoardReview(isHidden: true)];
        $first = $this->compose($this->eventAndWhatItHeld(), reviews: $hidden);
        $loose = [$this->event('e', new People(['a', 'b', 'x'])), $this->game('g1', new People(['a', 'b'])), $this->game('g2', new People(['x']), event: 'e')];

        $after = $this->compose($loose, before: $first, reviews: $hidden);

        $this->assertSame([true, false], [$this->find($after, 'g1')->hasEscaped, $this->find($after, 'g2')->hasEscaped]);
        $this->assertSame([1, 2], [$this->totals($after, $hidden)->activities, $this->totals($after, $hidden)->attendances]);

        // Until the board says something of it, however many times it is generated
        $this->assertTrue($this->find($this->compose($loose, before: $after, reviews: $hidden), 'g1')->hasEscaped);
        $this->assertFalse($this->find($this->compose($this->eventAndWhatItHeld(), before: $after, reviews: $hidden), 'g1')->hasEscaped);
    }

    /**
     * The tournament was the activity and is cancelled: the event it was one with would come out
     */
    public function test_an_event_hidden_as_its_tournament_is_marked_when_it_comes_out(): void
    {
        $hidden = [self::TOURNAMENTS.' t' => new BoardReview(isHidden: true)];
        $event = $this->event('e', new People(['a', 'x']));
        $first = $this->compose([$event, $this->tournament('t', new People(['a']), null, 'e')], reviews: $hidden);

        $this->assertTrue($this->find($this->compose([$event], before: $first, reviews: $hidden), 'e')->hasEscaped);
    }

    public function test_nothing_is_marked_when_nothing_was_held_back(): void
    {
        $after = $this->eventGone([]);

        $this->assertFalse($this->find($after, 'g1')->hasEscaped);
        $this->assertSame(3, $this->totals($after)->activities);
    }

    /**
     * Deleting an event leaves what it held on the website, saying no event
     *
     * @return array<string, array{bool}>
     */
    public static function waysToGo(): array
    {
        return ['deleted at once' => [false], 'taken off the website, and deleted later' => [true]];
    }

    #[DataProvider('waysToGo')]
    public function test_what_was_kept_out_with_its_event_stays_so_after_the_event_is_deleted(bool $isUnpublishedFirst): void
    {
        foreach ([[new BoardReview(isHidden: true), 0], [new BoardReview(inExternal: false), 3]] as [$review, $forMembers]) {
            $reviews = [self::EVENTS.' e' => $review];
            $after = $this->eventDeleted($reviews, $isUnpublishedFirst);

            // The second time there is only the report to say which event it was
            foreach ([$after, $this->compose($this->loose(), before: $after, reviews: $reviews)] as $draft) {
                $this->assertSame([0, 0, $forMembers], [$this->totals($draft, $reviews)->activities, (int) $this->totals($draft, $reviews)->attendances, $this->totals($draft, $reviews, Edition::Members)->activities]);
                $this->assertSame(['e', false], [$this->activity($draft, 's1', $reviews)->formerEvent?->id, $this->find($draft, 'g1')->hasEscaped]);
            }

            $this->assertSame([3, 4], [$this->totals($after)->activities, $this->totals($after)->attendances]);
        }
    }

    #[DataProvider('waysToGo')]
    public function test_a_deleted_event_that_is_kept_counts_its_people_once(bool $isUnpublishedFirst): void
    {
        $kept = [self::EVENTS.' e' => new BoardReview(isKept: true)];
        $before = $this->eventDeleted([], $isUnpublishedFirst);
        $after = $this->compose($this->loose(), before: $before, reviews: $kept);

        foreach ([$before, $after, $this->compose($this->loose(), before: $after, reviews: $kept)] as $draft) {
            $this->assertSame([1, 3, 3, 2], [$this->totals($draft, $kept)->activities, $this->totals($draft, $kept)->attendances, $this->totals($draft, $kept)->people, $this->totals($draft, $kept)->volunteers]);
            $this->assertSame('e', $this->activity($draft, 's1', $kept)->parent?->id);
        }
    }

    /**
     * The event goes on counting with what was known of it
     */
    public function test_what_loses_its_event_while_the_events_cannot_be_read_stays_within_it(): void
    {
        $first = $this->compose($this->eventAndWhatItHeld());
        $down = $this->compose($this->loose(), before: $first, answered: [self::GAMES, self::SESSIONS, self::TOURNAMENTS]);
        $this->assertSame([1, 3, 'e'], [$this->totals($down)->activities, $this->totals($down)->attendances, $this->find($down, 's1')->parent?->id]);

        // Once they are read the event is there, so they did leave it
        $back = $this->compose([$this->eventAndWhatItHeld()[0], ...$this->loose()], before: $down);
        $this->assertSame([4, 7, null], [$this->totals($back)->activities, $this->totals($back)->attendances, $this->find($back, 's1')->facts->eventId]);
    }

    public function test_one_that_moves_to_another_event_goes_with_that_one(): void
    {
        $first = $this->compose($this->eventAndWhatItHeld());
        $after = $this->compose([$this->event('other', new People(['a', 'b'])), $this->game('g1', new People(['a', 'b']), event: 'other')], before: $first);

        $this->assertSame('other', $this->find($after, 'g1')->parent?->id);
    }

    public function test_one_that_leaves_an_event_still_to_come_stands_on_its_own(): void
    {
        $first = $this->compose($this->eventAndWhatItHeld());
        $after = $this->compose($this->loose(), upcoming: [$this->event('e', null, day: '2026-09-01')->facts], before: $first);

        $this->assertNull($this->find($after, 'g1')->facts->eventId);
    }

    /**
     * Part of an event that already counts, it is not one more to come
     */
    public function test_one_put_off_after_its_event_is_deleted_is_still_part_of_it(): void
    {
        $first = $this->compose($this->eventAndWhatItHeld());
        $later = [$this->game('g1', new People(['a']), day: '2026-09-01')->facts];

        $this->assertSame([0, 1], [
            $this->compose([], upcoming: $later, before: $first, reviews: [self::EVENTS.' e' => new BoardReview(isKept: true)])->upcoming,
            $this->compose([], upcoming: $later, before: $first)->upcoming,
        ]);
    }

    /**
     * A game that was a session for a while is a game again: the board spoke of the session last
     */
    public function test_one_that_goes_back_to_what_it_was_is_told_by_the_row_that_was_alive(): void
    {
        $game = $this->game('g', new People(['a']));
        $session = $this->campaignSession('g', new People(['a']), 'c1');
        $hidden = [self::SESSIONS.' g' => new BoardReview(isHidden: true)];
        $draft = $this->compose([$session], before: $this->compose([$game]), reviews: $hidden);

        $this->assertTrue($this->find($this->compose([$game], before: $draft, reviews: $hidden), 'g')->hasEscaped);
    }

    /**
     * It is a session until nobody saves anything, and a game again: still as kept out as the board left it
     */
    public function test_a_game_kept_out_that_was_a_session_for_a_while_is_not_marked(): void
    {
        $game = $this->game('g', new People(['a']));

        foreach ([[new BoardReview(isHidden: true), []], [new BoardReview(inExternal: false), [Edition::Members]], [new BoardReview(inMembers: false), [Edition::External]]] as [$review, $editions]) {
            $reviews = [self::GAMES.' g' => $review];
            $asSession = $this->compose([$this->campaignSession('g', new People(['a']), 'c1')], before: $this->compose([$game], reviews: $reviews), reviews: $reviews);
            $this->assertTrue($this->session($asSession)->hasEscaped);

            $back = $this->compose([$game], before: $asSession, reviews: $reviews);
            foreach ([$back, $this->compose([$game], before: $back, reviews: $reviews)] as $draft) {
                $now = $this->reviewed($draft, $reviews)->activities[self::GAMES.' g'];
                $this->assertSame([false, $editions], [$now->web->hasEscaped, $now->editions]);
            }
        }
    }

    public function test_one_only_for_members_that_left_a_hidden_event_is_marked_until_something_is_saved(): void
    {
        $reviews = [self::EVENTS.' e' => new BoardReview(isHidden: true), self::GAMES.' g' => new BoardReview(inExternal: false)];
        $event = $this->event('e', new People(['a', 'b']));
        $draft = $this->compose([$event, $this->game('g', new People(['a']), event: 'e')], reviews: $reviews);

        foreach (range(1, 2) as $time) {
            $draft = $this->compose([$event, $this->game('g', new People(['a']))], before: $draft, reviews: $reviews);
            $this->assertTrue($this->find($draft, 'g')->hasEscaped, "Time {$time}");
        }
    }

    public function test_one_that_left_a_hidden_event_is_still_marked_once_it_is_a_session(): void
    {
        $hidden = [self::EVENTS.' e' => new BoardReview(isHidden: true)];
        $event = $this->event('e', new People(['a', 'b']));
        $within = $this->compose([$event, $this->game('g', new People(['a']), event: 'e')], reviews: $hidden);
        $left = $this->compose([$event, $this->game('g', new People(['a']))], before: $within, reviews: $hidden);
        $session = [$event, $this->campaignSession('g', new People(['a']), 'c1')];
        $asSession = $this->compose($session, before: $left, reviews: $hidden);

        $this->assertTrue($this->session($asSession)->hasEscaped);
        $this->assertTrue($this->session($this->compose($session, before: $asSession, reviews: $hidden))->hasEscaped);
    }

    /**
     * Both rows are gone: what comes back is the session, of the event it was in as a session
     */
    public function test_one_that_comes_back_is_of_the_event_its_own_row_says(): void
    {
        $session = $this->campaignSession('g', new People(['a']), 'c1', 'f');
        $draft = $this->compose([$this->event('e', new People(['a'])), $this->event('f', new People(['a'])), $this->game('g', new People(['a']), event: 'e')]);
        $draft = $this->compose([$session], before: $draft);
        $gone = $this->compose([], before: $draft);

        $this->assertSame('f', $this->session($this->compose([$this->withoutEvent($session)], before: $gone))->facts->eventId);
    }

    /**
     * It is another row, and what was written of the old one does not go with it
     */
    public function test_a_game_kept_out_that_is_a_session_now_is_marked(): void
    {
        $session = $this->campaignSession('g', new People(['a']), 'c1');

        foreach ([new BoardReview(isHidden: true), new BoardReview(inExternal: false)] as $review) {
            $reviews = [self::GAMES.' g' => $review];
            $first = $this->compose([$this->game('g', new People(['a']))], reviews: $reviews);
            $after = $this->compose([$session], before: $first, reviews: $reviews);
            $this->assertTrue($this->session($after)->hasEscaped);
            $this->assertTrue($this->session($this->compose([$session], before: $after, reviews: $reviews))->hasEscaped);

            // Also when the sessions could not be read at first, and the game was only gone
            $gone = $this->compose([], before: $first, answered: [self::GAMES], reviews: $reviews);
            $this->assertTrue($this->session($this->compose([$session], before: $gone, reviews: $reviews))->hasEscaped);
        }

        $first = $this->compose([$this->game('g', new People(['a']))]);
        $this->assertFalse($this->session($this->compose([$session], before: $first))->hasEscaped);
    }

    public function test_a_game_that_is_a_session_now_and_lost_its_event_is_still_of_it(): void
    {
        $hidden = [self::EVENTS.' e' => new BoardReview(isHidden: true)];
        $first = $this->compose([$this->event('e', new People(['a', 'b'])), $this->game('g', new People(['a']), event: 'e')], reviews: $hidden);
        $after = $this->compose([$this->campaignSession('g', new People(['a']), 'c1')], before: $first, reviews: $hidden);

        $this->assertSame(['e', false], [$this->session($after)->facts->eventId, $this->session($after)->hasEscaped]);
        $this->assertSame(0, $this->totals($after, $hidden)->activities);
    }

    private function session(Draft $draft): ReportActivity
    {
        return array_find($draft->activities, static fn (ReportActivity $activity): bool => $activity->facts->key->source === self::SESSIONS) ?? $this->fail('There is no session');
    }

    /**
     * @param  array<string, BoardReview>  $reviews
     */
    private function eventDeleted(array $reviews, bool $isUnpublishedFirst): Draft
    {
        $before = $isUnpublishedFirst ? $this->eventGone($reviews) : $this->compose($this->eventAndWhatItHeld(), reviews: $reviews);

        return $this->compose($this->loose(), before: $before, reviews: $reviews);
    }

    /**
     * @return list<ReadActivity>
     */
    private function loose(): array
    {
        return array_map($this->withoutEvent(...), array_slice($this->eventAndWhatItHeld(), 1));
    }

    /**
     * @param  array<string, BoardReview>  $reviews
     */
    private function eventGone(array $reviews): Draft
    {
        $first = $this->compose($this->eventAndWhatItHeld(), reviews: $reviews);

        return $this->compose(array_slice($this->eventAndWhatItHeld(), 1), before: $first, reviews: $reviews);
    }

    /**
     * @return list<ReadActivity>
     */
    private function eventAndWhatItHeld(): array
    {
        return [
            $this->event('e', new People(['a', 'b', 'x'])),
            $this->game('g1', new People(['a', 'b']), new People(['c']), 'e'),
            $this->game('g2', new People(['x']), new People(['c']), 'e'),
            $this->campaignSession('s1', new People(['b']), 'c1', 'e'),
        ];
    }

    /**
     * @param  array<string, BoardReview>  $reviews
     */
    private function activity(Draft $draft, string $id, array $reviews): ReviewedActivity
    {
        return $this->reviewed($draft, $reviews)->activities[$this->find($draft, $id)->facts->key->value()];
    }
}
