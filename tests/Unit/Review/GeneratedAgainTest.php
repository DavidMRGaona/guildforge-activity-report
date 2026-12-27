<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit\Review;

use App\Domain\PeriodActivities\PeriodActivityKind;
use Modules\ActivityReport\Domain\Draft\ActivityFacts;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\Draft;
use Modules\ActivityReport\Domain\Draft\People;
use Modules\ActivityReport\Domain\Draft\ReadActivity;
use Modules\ActivityReport\Domain\Review\AttendanceCorrection;
use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Domain\Review\ReviewedReport;
use Modules\ActivityReport\Tests\Support\BuildsWebActivities;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * A report that was just generated never asks to be generated: nothing would change, and it could not be
 * closed ever
 */
final class GeneratedAgainTest extends TestCase
{
    use BuildsWebActivities;

    private const string SHORT = '2026-07-01';

    private const string WHOLE = '2027-01-01';

    private Randomizer $random;

    /**
     * It is a session now, on a day the shorter period leaves out
     */
    public function test_one_kept_whose_other_row_is_out_of_the_period_is_settled(): void
    {
        $kept = [self::GAMES.' g' => new BoardReview(isKept: true)];
        $gone = $this->compose([], before: $this->compose([$this->game('g', new People(['a']))]), reviews: $kept);
        $moved = $this->compose([$this->campaignSession('g', new People(['a']), 'c1', day: '2026-10-10')], before: $gone, reviews: $kept);

        $short = $this->compose([], before: $moved, until: self::SHORT, reviews: $kept);

        $this->assertSettled($short, $kept);
        $game = $this->reviewed($short, $kept)->activities[self::GAMES.' g'];
        $this->assertSame([true, false, false, true], [$game->isReplaced, $game->counts, $game->web->wasCounted, $game->goesOnClosing()]);
        $this->assertSame(0, $this->totals($short, $kept)->activities);
    }

    /**
     * Things that come and go, as a game or as a session, on one day or another, still to come, of an event or
     * loose, with sources that fail, a period that changes and a board that writes in between. Always the same.
     */
    public function test_no_history_leaves_a_report_that_asks_for_ever(): void
    {
        $seen = ['kept' => 0, 'replaced and kept' => 0, 'out of the period' => 0, 'let go' => 0];

        for ($seed = 1; $seed <= 1500; $seed++) {
            $this->random = new Randomizer(new Mt19937($seed));
            $draft = null;
            $until = self::WHOLE;

            for ($step = 1; $step <= 5; $step++) {
                $reviews = $this->someReviews();
                $seen['let go'] += $draft instanceof Draft && $this->report($draft, $reviews)->isOutdated() ? 1 : 0;
                $before = $until;
                $until = $this->maybe(3) ? self::SHORT : self::WHOLE;
                [$started, $upcoming] = $this->web($until);
                $answered = array_values(array_filter([self::EVENTS, self::GAMES, self::SESSIONS, 'game-tables.other'], fn (): bool => ! $this->maybe(4)));
                $isAnswered = static fn (ReadActivity|ActivityFacts $given): bool => in_array(($given instanceof ReadActivity ? $given->facts : $given)->key->source, $answered, true);

                $draft = $this->compose(
                    array_values(array_filter($started, $isAnswered)),
                    array_values(array_filter($upcoming, $isAnswered)),
                    // The players of a campaign in another period would be somebody else's
                    $draft instanceof Draft && $before !== $until ? new Draft($draft->activities, [], $draft->distinct, $draft->counted, $draft->upcoming) : $draft,
                    $answered,
                    until: $until,
                    reviews: $reviews,
                );

                $this->assertSettled($draft, $reviews, "Year {$seed}, step {$step}");

                foreach ($this->reviewed($draft, $reviews)->activities as $activity) {
                    $seen['kept'] += $activity->isKept() ? 1 : 0;
                    $seen['replaced and kept'] += $activity->isReplaced && $activity->review->isKept ? 1 : 0;
                    $seen['out of the period'] += $activity->web->state === ActivityState::OutOfPeriod ? 1 : 0;
                }
            }
        }

        foreach ($seen as $what => $times) {
            $this->assertGreaterThan(200, $times, $what);
        }
    }

    /**
     * @param  array<string, BoardReview>  $reviews
     */
    private function assertSettled(Draft $draft, array $reviews, string $message = ''): void
    {
        $report = $this->report($draft, $reviews);

        foreach ($report->draft->activities as $key => $activity) {
            $this->assertSame($activity->counts, $activity->web->wasCounted, "{$message}: {$key}");
        }

        $this->assertFalse($report->isOutdated(), $message);
    }

    /**
     * @param  array<string, BoardReview>  $reviews
     */
    private function report(Draft $draft, array $reviews): ReviewedReport
    {
        return new ReviewedReport($this->reviewed($draft, $reviews), distinct: $draft->distinct);
    }

    /**
     * @return array{list<ReadActivity>, list<ActivityFacts>} what had started and what is still to come
     */
    private function web(string $until): array
    {
        $started = $upcoming = [];

        if (! $this->maybe(3)) {
            $started[] = $this->event('e1', new People($this->some(5), guests: 1));
        }

        foreach (['g1', 'g2', 'g3'] as $id) {
            $event = $this->maybe(2) ? 'e1' : null;
            $day = $this->maybe(3) ? '2026-10-10' : '2026-03-14';

            match ($this->random->getInt(0, 5)) {
                0, 1 => $started[] = $this->game($id, new People($this->some(4)), new People($this->some(2)), $event, $day),
                2, 3 => $started[] = $this->campaignSession($id, $this->maybe(4) ? null : new People($this->some(4)), 'c1', $event, $day),
                4 => $upcoming[] = $this->facts($this->maybe(2) ? self::GAMES : self::SESSIONS, $id, PeriodActivityKind::GameSession, '2026-11-01', $event),
                5 => null,
            };
        }

        return [
            array_values(array_filter($started, static fn (ReadActivity $activity): bool => $activity->day < $until)),
            $until === self::WHOLE ? $upcoming : [],
        ];
    }

    /**
     * @return array<string, BoardReview>
     */
    private function someReviews(): array
    {
        $reviews = [];
        foreach ([self::EVENTS.' e1', ...array_map(static fn (string $id): string => self::GAMES.' '.$id, ['g1', 'g2', 'g3']), ...array_map(static fn (string $id): string => self::SESSIONS.' '.$id, ['g1', 'g2', 'g3'])] as $key) {
            $reviews[$key] = new BoardReview(
                new Corrections(
                    attendance: $this->maybe(5) ? AttendanceCorrection::of($this->random->getInt(0, 6)) : null,
                    volunteers: $this->maybe(5) ? $this->random->getInt(0, 3) : null,
                ),
                isHidden: $this->maybe(5),
                inExternal: ! $this->maybe(5),
                isKept: $this->maybe(2),
            );
        }

        return $reviews;
    }

    /**
     * @return list<string>
     */
    private function some(int $most): array
    {
        return array_slice($this->random->shuffleArray(['a', 'b', 'c', 'x', 'y']), 0, $this->random->getInt(0, $most));
    }

    private function maybe(int $oneIn): bool
    {
        return $this->random->getInt(1, $oneIn) === 1;
    }
}
