<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit\Review;

use Modules\ActivityReport\Domain\Draft\ActivityKey;
use Modules\ActivityReport\Domain\Draft\Draft;
use Modules\ActivityReport\Domain\Draft\People;
use Modules\ActivityReport\Domain\Draft\ReadActivity;
use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Tests\Support\BuildsWebActivities;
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

        foreach (['g1', 'g2'] as $game) {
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
        $this->assertSame([0, 2], [$this->totals($after, $members)->activities, $this->totals($after, $members, Edition::Members)->activities]);
    }

    public function test_once_the_event_is_shown_again_they_stand_on_their_own(): void
    {
        $after = $this->eventGone([self::EVENTS.' e' => new BoardReview(isHidden: true)]);
        $shown = [self::EVENTS.' e' => new BoardReview(revision: 2)];

        $this->assertNull($this->activity($after, 'g1', $shown)->formerEvent);
        $this->assertSame([2, 3, true], [$this->totals($after, $shown)->activities, $this->totals($after, $shown)->attendances, $this->totals($after, $shown)->outdated]);
    }

    /**
     * It no longer says which event it was in, so nobody can tell: it is shown, and said
     */
    public function test_one_that_no_longer_says_its_event_is_shown_and_marked(): void
    {
        $hidden = [self::EVENTS.' e' => new BoardReview(isHidden: true)];
        $first = $this->compose($this->eventWithTwoGames(), reviews: $hidden);
        $loose = [$this->game('g1', new People(['a', 'b'])), $this->game('g2', new People(['x']), event: 'e')];

        $after = $this->compose($loose, before: $first, reviews: $hidden);

        $this->assertSame([true, false], [$this->find($after, 'g1')->hasEscaped, $this->find($after, 'g2')->hasEscaped]);
        $this->assertSame([1, 2], [$this->totals($after, $hidden)->activities, $this->totals($after, $hidden)->attendances]);

        // Until the board says something of it, however many times it is generated
        $this->assertTrue($this->find($this->compose($loose, before: $after, reviews: $hidden), 'g1')->hasEscaped);
        $this->assertFalse($this->find($this->compose($this->eventWithTwoGames(), before: $after, reviews: $hidden), 'g1')->hasEscaped);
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
        $this->assertSame(2, $this->totals($after)->activities);
    }

    /**
     * @param  array<string, BoardReview>  $reviews
     */
    private function eventGone(array $reviews): Draft
    {
        $first = $this->compose($this->eventWithTwoGames(), reviews: $reviews);

        return $this->compose(array_slice($this->eventWithTwoGames(), 1), before: $first, reviews: $reviews);
    }

    /**
     * @return list<ReadActivity>
     */
    private function eventWithTwoGames(): array
    {
        return [
            $this->event('e', new People(['a', 'b', 'x'])),
            $this->game('g1', new People(['a', 'b']), new People(['c']), 'e'),
            $this->game('g2', new People(['x']), new People(['c']), 'e'),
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
