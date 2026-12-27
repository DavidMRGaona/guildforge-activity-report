<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit\Review;

use App\Domain\PeriodActivities\PeriodActivityKind;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\Draft;
use Modules\ActivityReport\Domain\Draft\People;
use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Domain\Review\Placement;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Tests\Support\BuildsWebActivities;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which activities closing a report deletes, and what they leave to the ones that stay
 */
final class LeftBehindTest extends TestCase
{
    use BuildsWebActivities;

    public function test_only_what_is_gone_and_nobody_keeps_goes(): void
    {
        $first = $this->compose([
            $this->game('current', new People(['a'])),
            $this->game('gone', new People(['a'])),
            $this->game('kept', new People(['a'])),
            $this->game('hidden', new People(['a'])),
            $this->game('later', new People(['a'])),
            $this->game('session', new People(['a'])),
            $this->tournament('unread', new People(['a'])),
        ]);
        $reviews = [
            self::GAMES.' kept' => new BoardReview(isKept: true),
            self::GAMES.' hidden' => new BoardReview(isHidden: true),
            // Kept once, but it would count twice: the row of the session is the one that counts
            self::GAMES.' session' => new BoardReview(isKept: true),
        ];
        $draft = $this->withManual($this->compose(
            [$this->game('current', new People(['a'])), $this->campaignSession('session', new People(['a']), 'c1')],
            [$this->facts(self::GAMES, 'later', PeriodActivityKind::GameSession, '2026-11-01')],
            $first,
            answered: [self::EVENTS, self::GAMES, self::SESSIONS],
            reviews: $reviews,
        ), 5);

        $this->assertSame([self::GAMES.' gone', self::GAMES.' hidden', self::GAMES.' session'], $this->going($draft, $reviews));

        $out = $this->compose([], before: $this->compose([$this->game('g', new People(['a']), day: '2026-05-20')]), until: '2026-05-01');
        $this->assertSame([], $this->going($out, []));
    }

    /**
     * The same rule as the place: only what the last generation was told
     */
    public function test_what_the_last_generation_was_not_told_stays_gone_and_does_not_go(): void
    {
        $gone = $this->compose([], before: $this->compose([$this->game('g', new People(['a']), day: '2026-05-20')]));
        $this->assertSame([self::GAMES.' g'], $this->going($gone, []));

        foreach ([
            'nobody answered' => $this->compose([], before: $gone, answered: []),
            'only the others' => $this->compose([], before: $gone, answered: [self::EVENTS, self::SESSIONS]),
            'out of the period' => $this->compose([], before: $gone, until: '2026-05-01'),
        ] as $why => $draft) {
            $this->assertSame(ActivityState::Gone, $this->find($draft, 'g')->state, $why);
            $this->assertSame([], $this->going($draft, []), $why);
            $this->assertSame([self::GAMES.' g'], $this->going($this->compose([], before: $draft), []), $why);
        }

        // Its own source fails, and another one of its module gives it
        $session = $this->compose([$this->campaignSession('g', new People(['a']), 'c1')], before: $gone, answered: [self::SESSIONS]);
        $this->assertSame([self::GAMES.' g'], $this->going($session, []));
        $this->assertSame([], $this->going($this->compose([], before: $session, answered: []), []));
    }

    public function test_what_an_event_that_stays_keeps_out_is_still_its_own(): void
    {
        $game = $this->game('g', new People(['a']), event: 'e');
        $reviews = [self::EVENTS.' e' => new BoardReview(isHidden: true)];
        $gone = $this->compose([$game], before: $this->compose([$this->event('e', new People(['a'])), $game], reviews: $reviews), reviews: $reviews);
        $this->assertCount(1, $this->reviewed($gone, $reviews)->inherited());

        $unread = $this->compose([$game], before: $gone, answered: [self::GAMES], reviews: $reviews);
        $this->assertSame([], $this->reviewed($unread, $reviews)->inherited());
        $this->assertTrue($this->reviewed($unread, $reviews)->activities[self::GAMES.' g']->isHidden);
    }

    /**
     * @return array<string, array{BoardReview, BoardReview|null, array{bool, bool, bool}|null}>
     */
    public static function whatIsSaid(): array
    {
        return [
            'hidden with it' => [new BoardReview(isHidden: true), null, [true, true, true]],
            'only for members with it' => [new BoardReview(inExternal: false), null, [false, false, true]],
            'only external with it' => [new BoardReview(inMembers: false), new BoardReview, [false, true, false]],
            'each out of another edition' => [new BoardReview(inExternal: false), new BoardReview(inMembers: false), [false, false, false]],
            'nothing held back' => [new BoardReview(new Corrections('Otra')), null, null],
            'already as its event' => [new BoardReview(isHidden: true), new BoardReview(isHidden: true), null],
        ];
    }

    /**
     * What the board said of an event holds for what it had after it goes, and then there is no event to ask
     *
     * @param  array{bool, bool, bool}|null  $expected  hidden, in the external edition and in the one for members
     */
    #[DataProvider('whatIsSaid')]
    public function test_what_was_said_of_an_event_passes_to_what_it_had(BoardReview $ofEvent, ?BoardReview $own, ?array $expected): void
    {
        $game = $this->game('g', new People(['a']), event: 'e');
        $reviews = array_filter([self::EVENTS.' e' => $ofEvent, self::GAMES.' g' => $own]);
        $draft = $this->compose([$game], before: $this->compose([$this->event('e', new People(['a'])), $game], reviews: $reviews), reviews: $reviews);
        $inherited = $this->reviewed($draft, $reviews)->inherited();

        if ($expected === null) {
            $this->assertSame([], $inherited);

            return;
        }

        $this->assertSame([self::GAMES.' g'], array_keys($inherited));
        $review = $inherited[self::GAMES.' g'];
        $this->assertSame($expected, [$review->isHidden, $review->inExternal, $review->inMembers]);
        $this->assertSame(Placement::OnItsOwn, $review->placement);
    }

    public function test_what_is_said_of_the_activity_itself_stays_with_what_it_inherits(): void
    {
        $game = $this->game('g', new People(['a']), event: 'e');
        $reviews = [self::EVENTS.' e' => new BoardReview(isHidden: true), self::GAMES.' g' => new BoardReview(new Corrections('Otra', description: 'Una tarde'), placement: Placement::Within, revision: 3)];
        $draft = $this->compose([$game], before: $this->compose([$this->event('e', new People(['a'])), $game], reviews: $reviews), reviews: $reviews);

        $review = $this->reviewed($draft, $reviews)->inherited()[self::GAMES.' g'];

        $this->assertSame(['Otra', 'Una tarde', Placement::Within, 4, true], [$review->corrections->title, $review->corrections->description, $review->placement, $review->revision, $review->isHidden]);
    }

    /**
     * It does not count now, and would come out if the period or its day changed after the report is reopened
     */
    public function test_one_that_does_not_count_inherits_too_and_one_that_goes_does_not(): void
    {
        $event = $this->event('e', new People(['a']));
        $game = $this->game('g', new People(['a']), event: 'e');
        $reviews = [self::EVENTS.' e' => new BoardReview(isHidden: true)];
        $first = $this->compose([$event, $game], reviews: $reviews);

        $putOff = $this->compose([], [$this->facts(self::GAMES, 'g', PeriodActivityKind::GameSession, '2026-11-01', 'e')], $first, reviews: $reviews);
        $inherited = $this->reviewed($putOff, $reviews)->inherited();
        $this->assertSame([self::GAMES.' g'], array_keys($inherited));
        $this->assertSame([true, Placement::Apart], [$inherited[self::GAMES.' g']->isHidden, $inherited[self::GAMES.' g']->placement]);

        $this->assertSame([], $this->reviewed($this->compose([], before: $first, reviews: $reviews), $reviews)->inherited());
    }

    public function test_an_event_that_stays_leaves_nothing_to_anybody(): void
    {
        $event = $this->event('e', new People(['a']));
        $game = $this->game('g', new People(['a']), event: 'e');

        foreach ([new BoardReview(isHidden: true), new BoardReview(isHidden: true, isKept: true)] as $isKept => $ofEvent) {
            $reviews = [self::EVENTS.' e' => $ofEvent];
            $first = $this->compose([$event, $game], reviews: $reviews);
            $draft = $isKept === 0 ? $first : $this->compose([$game], before: $first, reviews: $reviews);

            $this->assertSame([], $this->reviewed($draft, $reviews)->inherited());
        }
    }

    /**
     * @param  array<string, BoardReview>  $reviews
     * @return list<string>
     */
    private function going(Draft $draft, array $reviews): array
    {
        return array_keys(array_filter($this->reviewed($draft, $reviews)->activities, static fn (ReviewedActivity $activity): bool => $activity->goesOnClosing()));
    }
}
