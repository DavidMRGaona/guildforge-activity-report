<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit\Review;

use Modules\ActivityReport\Domain\Draft\Draft;
use Modules\ActivityReport\Domain\Draft\People;
use Modules\ActivityReport\Domain\Draft\ReadActivity;
use Modules\ActivityReport\Domain\Review\AttendanceCorrection;
use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Tests\Support\BuildsWebActivities;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * «Al menos N» against who was really there, in years made at random: whatever the board hides, takes
 * out of an edition or corrects, before or after generating, N is never more than the people there were.
 * Always the same years, so a failure repeats.
 */
final class AlwaysAtLeastTest extends TestCase
{
    use BuildsWebActivities;

    private Randomizer $random;

    /** @var array<string, array{web: ReadActivity, came: list<string>, ran: list<string>, event: string|null}> by key */
    private array $year = [];

    public function test_it_is_never_more_than_there_were(): void
    {
        $changed = 0;

        for ($seed = 1; $seed <= 400; $seed++) {
            $this->random = new Randomizer(new Mt19937($seed));
            $this->makeYear();
            $web = array_column($this->year, 'web');
            $before = $this->someReviews();
            $after = $this->someReviews();

            $draft = $this->compose($web, reviews: $before);
            $this->assertHolds($draft, $before, $seed);
            // The board goes on, and then generates again, perhaps with a source that fails
            $this->assertHolds($draft, $after, $seed);
            $changed += $this->totals($draft, $after)->outdated ? 1 : 0;
            $answered = $this->random->getInt(0, 1) === 1 ? [self::EVENTS, self::GAMES] : [self::EVENTS];
            $read = array_values(array_filter($web, static fn (ReadActivity $activity): bool => in_array($activity->facts->key->source, $answered, true)));
            $again = $this->compose($read, before: $draft, answered: $answered, reviews: $after);
            $this->assertHolds($again, $after, $seed);
            $this->assertHolds($again, $before, $seed);
        }

        $this->assertGreaterThan(300, $changed);
    }

    /**
     * Twelve people without repeating, some with an account and some who never have one
     */
    private function makeYear(): void
    {
        $this->year = [];
        $everybody = range('a', 'l');

        foreach (range(1, $this->random->getInt(2, 6)) as $number) {
            $event = $this->random->getInt(0, 2) === 0 ? 'e1' : null;
            $came = $this->some($everybody, 8);
            $ran = $this->some($everybody, 3);
            $web = $this->game("g{$number}", $this->asRead($came), $this->asRead($ran), $event);
            $this->year[$web->facts->key->value()] = ['web' => $web, 'came' => $came, 'ran' => $ran, 'event' => $event === null ? null : self::EVENTS.' '.$event];
        }

        $there = $this->some($everybody, 5);
        $people = $this->asRead($there);
        $accounts = $people->accounts;
        $withoutAccount = $people->withoutAccount();
        $ran = [];
        foreach ($this->year as $game) {
            if ($game['event'] !== null) {
                $there = [...$there, ...$game['came']];
                $ran = [...$ran, ...$game['ran']];
                $accounts = [...$accounts, ...($game['web']->attendees->accounts ?? [])];
                // Whoever has no account is one more at each game
                $withoutAccount += $game['web']->attendees?->withoutAccount() ?? 0;
            }
        }

        $web = $this->event('e1', new People($accounts, unidentified: $withoutAccount));
        $this->year[$web->facts->key->value()] = ['web' => $web, 'came' => array_values(array_unique($there)), 'ran' => array_values(array_unique($ran)), 'event' => null];
    }

    /**
     * The board only writes what is true: how many of whoever is said to have come did
     *
     * @return array<string, BoardReview>
     */
    private function someReviews(): array
    {
        $reviews = [];
        foreach ($this->year as $key => $activity) {
            $isWithin = $activity['event'] !== null;
            $reviews[$key] = new BoardReview(
                new Corrections(
                    attendance: ! $isWithin && $this->random->getInt(0, 3) === 0 ? AttendanceCorrection::of($this->random->getInt(0, count($activity['came']))) : null,
                    volunteers: ! $isWithin && $this->random->getInt(0, 3) === 0 && $activity['ran'] !== [] ? $this->random->getInt(0, count($activity['ran'])) : null,
                ),
                isHidden: $this->random->getInt(0, 4) === 0,
                inExternal: $this->random->getInt(0, 4) !== 0,
            );
        }

        return $reviews;
    }

    /**
     * @param  array<string, BoardReview>  $reviews
     */
    private function assertHolds(Draft $draft, array $reviews, int $seed): void
    {
        foreach (Edition::cases() as $edition) {
            $totals = $this->totals($draft, $reviews, $edition);

            foreach (['came' => $totals->people, 'ran' => $totals->volunteers] as $what => $atLeast) {
                $this->assertLessThanOrEqual($this->fewest($what, $reviews, $edition), (int) $atLeast, "Year {$seed}, {$edition->value}: {$what}");
            }
        }
    }

    /**
     * The fewest different people there can have been: whoever is known to have come where nothing is
     * corrected, and where it is, the ones that were elsewhere first. As many as the web says are the ones
     * it says.
     *
     * @param  'came'|'ran'  $what
     * @param  array<string, BoardReview>  $reviews
     */
    private function fewest(string $what, array $reviews, Edition $edition): int
    {
        $sure = [];
        $corrected = [];

        foreach ($this->year as $key => $activity) {
            $holder = $activity['event'] ?? $key;
            if (! $reviews[$holder]->isShownIn($edition) || $activity['event'] !== null) {
                continue;
            }

            $corrections = $reviews[$key]->corrections;
            $figure = $what === 'came' ? $corrections->attendance?->total : $corrections->volunteers;
            $isCorrected = $figure !== null && $figure !== ($what === 'came' ? $activity['web']->attendees?->count() : count($activity['ran']));

            if ($isCorrected) {
                $corrected[] = $figure;
            } else {
                $sure = [...$sure, ...$activity[$what]];
            }
        }

        return max(count(array_unique($sure)), 0, ...$corrected);
    }

    /**
     * @param  list<string>  $from
     * @return list<string>
     */
    private function some(array $from, int $most): array
    {
        $some = $this->random->shuffleArray($from);

        return array_slice($some, 0, $this->random->getInt(0, min($most, count($some))));
    }

    /**
     * Up to `h` they have an account; the rest are guests
     *
     * @param  list<string>  $people
     */
    private function asRead(array $people): People
    {
        $accounts = array_values(array_filter($people, static fn (string $person): bool => $person <= 'h'));

        return new People($accounts, guests: count($people) - count($accounts));
    }
}
