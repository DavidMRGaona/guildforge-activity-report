<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit\Review;

use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\Draft;
use Modules\ActivityReport\Domain\Draft\People;
use Modules\ActivityReport\Domain\Draft\ReadActivity;
use Modules\ActivityReport\Domain\Draft\ReportActivity;
use Modules\ActivityReport\Domain\Review\AttendanceCorrection;
use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Domain\Review\ReviewedReport;
use Modules\ActivityReport\Tests\Support\BuildsWebActivities;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * «Al menos N» against who was really there, in years made at random: whatever the board hides, takes
 * out of an edition, corrects, keeps, adds or deletes, before or after generating, N is never more than the
 * people there were, and the activities and attendances are exactly the ones there are to count.
 * Always the same years, so a failure repeats.
 */
final class AlwaysAtLeastTest extends TestCase
{
    use BuildsWebActivities;

    private Randomizer $random;

    /** @var array<string, array{web: ReadActivity, came: list<string>, ran: list<string>, event: string|null}> by key */
    private array $year = [];

    /** @var array<string, true> what the web no longer gives, by key */
    private array $gone = [];

    /** @var array<string, array{came: int, ran: int}> what the board added, by id */
    private array $byHand = [];

    public function test_it_is_never_more_than_there_were(): void
    {
        $seen = ['outdated' => 0, 'kept event' => 0, 'deleted' => 0, 'deleted event' => 0, 'event without answer' => 0];

        for ($seed = 1; $seed <= 500; $seed++) {
            $this->random = new Randomizer(new Mt19937($seed));
            $this->makeYear();
            $web = array_column($this->year, 'web');
            [$before, $after, $last] = [$this->someReviews(), $this->someReviews(), $this->someReviews()];

            $draft = $this->addByHand($this->compose($web, reviews: $before), 'before');
            $this->assertHolds($draft, $before, $seed);
            $draft = $this->deleteByHand($this->compose($web, before: $draft, reviews: $before), 'before');
            $seen['deleted'] += $this->byHand === [] ? 1 : 0;
            $this->assertHolds($draft, $before, $seed);

            // The board goes on, and then generates again, perhaps with a source that fails and without
            // some of what the web gave
            $draft = $this->addByHand($draft, 'after');
            $this->assertHolds($draft, $after, $seed);
            $seen['outdated'] += $this->totals($draft, $after)->outdated ? 1 : 0;
            $answered = [[self::EVENTS, self::GAMES], [self::EVENTS], [self::GAMES]][$this->random->getInt(0, 2)];
            $this->gone = array_filter(array_map(fn (array $activity): bool => in_array($activity['web']->facts->key->source, $answered, true) && $this->maybe(3), $this->year));
            $read = array_values(array_filter($web, fn (ReadActivity $activity): bool => in_array($activity->facts->key->source, $answered, true) && ! isset($this->gone[$activity->facts->key->value()])));

            // Deleted and not only taken off the website, which may be known while the events cannot be read
            if ((isset($this->gone[self::EVENTS.' e1']) || ! in_array(self::EVENTS, $answered, true)) && $this->maybe(2)) {
                $read = array_map($this->withoutEvent(...), $read);
                $seen[isset($this->gone[self::EVENTS.' e1']) ? 'deleted event' : 'event without answer']++;
            }

            $again = $this->compose($read, before: $draft, answered: $answered, reviews: $after);
            foreach ([$after, $last, $before] as $reviews) {
                $this->assertHolds($again, $reviews, $seed);
                $seen['kept event'] += isset($this->gone[self::EVENTS.' e1']) && $reviews[self::EVENTS.' e1']->isKept ? 1 : 0;
            }
            $again = $this->deleteByHand($again, 'after');
            $this->assertHolds($again, $last, $seed);
            $this->assertHolds($this->compose($read, before: $again, answered: $answered, reviews: $last), $last, $seed);
        }

        foreach ($seen as $what => $times) {
            $this->assertGreaterThan(50, $times, $what);
        }
    }

    /**
     * Closing a report deletes what is gone and nobody keeps. Whatever can be closed says the same after.
     */
    public function test_deleting_what_is_gone_changes_nothing_that_is_told(): void
    {
        $seen = ['deleted' => 0, 'inherited' => 0, 'changed since' => 0, 'unread' => 0];

        for ($seed = 1; $seed <= 1500; $seed++) {
            $this->random = new Randomizer(new Mt19937($seed));
            $this->makeYear();
            $web = array_column($this->year, 'web');
            [$reviews, $since] = [$this->someReviews(), $this->someReviews()];
            $read = array_values(array_filter($web, fn (ReadActivity $activity): bool => ! $this->maybe($activity->facts->key->source === self::EVENTS ? 2 : 3)));
            $answered = $this->maybe(4) ? [self::GAMES] : [self::EVENTS, self::GAMES];
            $draft = $this->compose(array_values(array_filter($read, static fn (ReadActivity $activity): bool => in_array($activity->facts->key->source, $answered, true))), before: $this->compose($web, reviews: $reviews), answered: $answered, reviews: $reviews);

            // Generated once more, and nobody can tell of some of what was gone
            if ($this->maybe(3)) {
                $left = $this->maybe(2) ? self::EVENTS : self::GAMES;
                $draft = $this->compose(array_values(array_filter($read, static fn (ReadActivity $activity): bool => $activity->facts->key->source === $left)), before: $draft, answered: [$left], reviews: $reviews);
                $seen['unread'] += array_any($draft->activities, static fn (ReportActivity $activity): bool => $activity->state === ActivityState::Gone && ! $activity->isToldGone) ? 1 : 0;
            }

            foreach ([$reviews, $since] as $said) {
                $before = $this->reviewed($draft, $said);

                if (new ReviewedReport($before, distinct: $draft->distinct)->isOutdated()) {
                    // It has to be generated again before it is closed
                    continue;
                }

                $stay = array_filter($before->activities, static fn (ReviewedActivity $activity): bool => ! $activity->goesOnClosing());
                $inherited = $before->inherited();
                $left = new Draft(
                    array_values(array_filter($draft->activities, static fn (ReportActivity $activity): bool => isset($stay[$activity->facts->key->value()]))),
                    $draft->campaigns,
                    $draft->distinct,
                    $draft->counted,
                    $draft->upcoming,
                );
                $saidOfThem = array_intersect_key([...$said, ...$inherited], $stay);

                foreach (Edition::cases() as $edition) {
                    $this->assertEquals($this->totals($draft, $said, $edition), $this->totals($left, $saidOfThem, $edition), "Year {$seed}, {$edition->value}");
                }
                $this->assertSame($this->told($stay), $this->told($this->reviewed($left, $saidOfThem)->activities), "Year {$seed}");

                $seen['deleted'] += count($stay) < count($before->activities) ? 1 : 0;
                $seen['inherited'] += $inherited === [] ? 0 : 1;
                $seen['changed since'] += $said === $since && count($stay) < count($before->activities) ? 1 : 0;
            }
        }

        foreach (['deleted' => 500, 'inherited' => 40, 'changed since' => 10, 'unread' => 200] as $what => $times) {
            $this->assertGreaterThanOrEqual($times, $seen[$what], $what);
        }
    }

    /**
     * @param  array<string, ReviewedActivity>  $activities
     * @return array<string, array<mixed>>
     */
    private function told(array $activities): array
    {
        return array_map(static fn (ReviewedActivity $activity): array => [
            $activity->counts,
            $activity->isHidden,
            $activity->editions,
            $activity->parent?->value(),
            $activity->attendance->total,
            $activity->attendance->leastPeople,
            $activity->volunteers->count,
            $activity->volunteers->count !== null && $activity->volunteers->partial,
        ], $activities);
    }

    private function addByHand(Draft $draft, string $id): Draft
    {
        if (! $this->maybe(2)) {
            return $draft;
        }

        $this->byHand[$id] = ['came' => $this->random->getInt(0, 15), 'ran' => $this->random->getInt(0, 6)];

        return $this->withManual($draft, $this->byHand[$id]['came'], $this->byHand[$id]['ran'], $id);
    }

    private function deleteByHand(Draft $draft, string $id): Draft
    {
        if (! isset($this->byHand[$id]) || ! $this->maybe(2)) {
            return $draft;
        }

        unset($this->byHand[$id]);

        return $this->withoutManual($draft, $id);
    }

    private function maybe(int $oneIn): bool
    {
        return $this->random->getInt(1, $oneIn) === 1;
    }

    /**
     * Twelve people without repeating, some with an account and some who never have one
     */
    private function makeYear(): void
    {
        $this->year = $this->gone = $this->byHand = [];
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
                isKept: $this->maybe(2),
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
            $this->assertSame($this->toCount($reviews, $edition), [$totals->activities, $totals->attendances], "Year {$seed}, {$edition->value}");

            foreach (['came' => $totals->people, 'ran' => $totals->volunteers] as $what => $atLeast) {
                $this->assertLessThanOrEqual($this->fewest($what, $reviews, $edition), (int) $atLeast, "Year {$seed}, {$edition->value}: {$what}");
            }
        }
    }

    /**
     * How many activities there are to count in an edition, and how many attendances they have
     *
     * @param  array<string, BoardReview>  $reviews
     * @return array{int, int}
     */
    private function toCount(array $reviews, Edition $edition): array
    {
        $attendances = array_column($this->byHand, 'came');
        foreach ($this->year as $key => $activity) {
            if ($this->isOnItsOwn($key, $reviews, $edition)) {
                $attendances[] = $reviews[$key]->corrections->attendance->total ?? (int) $activity['web']->attendees?->count();
            }
        }

        return [count($attendances), array_sum($attendances)];
    }

    /**
     * Within its event while that one counts, and on its own but as shown as the event after it goes
     *
     * @param  array<string, BoardReview>  $reviews
     */
    private function isOnItsOwn(string $key, array $reviews, Edition $edition): bool
    {
        $event = $this->year[$key]['event'];

        return $this->counts($key, $reviews) && $reviews[$key]->isShownIn($edition)
            && ($event === null || (! $this->counts($event, $reviews) && $reviews[$event]->isShownIn($edition)));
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
        $figures = array_column($this->byHand, $what);

        foreach ($this->year as $key => $activity) {
            if (! $this->isOnItsOwn($key, $reviews, $edition)) {
                continue;
            }

            $corrections = $reviews[$key]->corrections;
            $figure = $what === 'came' ? $corrections->attendance?->total : $corrections->volunteers;
            $isCorrected = $figure !== null && $figure !== ($what === 'came' ? $activity['web']->attendees?->count() : count($activity['ran']));

            if ($isCorrected) {
                $figures[] = $figure;
            } else {
                $sure = [...$sure, ...($what === 'ran' && $key === self::EVENTS.' e1' ? $this->whoRanTheEvent($reviews) : $activity[$what])];
            }
        }

        return max([count(array_unique($sure)), ...$figures]);
    }

    /**
     * @param  array<string, BoardReview>  $reviews
     */
    private function counts(string $key, array $reviews): bool
    {
        return ! isset($this->gone[$key]) || $reviews[$key]->isKept;
    }

    /**
     * Whoever ran what it still holds. Of one that is kept and holds nothing any more, the ones last known.
     *
     * @param  array<string, BoardReview>  $reviews
     * @return list<string>
     */
    private function whoRanTheEvent(array $reviews): array
    {
        $held = array_filter($this->year, fn (array $game, string $key): bool => $game['event'] !== null && $this->counts($key, $reviews), ARRAY_FILTER_USE_BOTH);

        return $held === [] && isset($this->gone[self::EVENTS.' e1'])
            ? $this->year[self::EVENTS.' e1']['ran']
            : array_merge(...array_column($held, 'ran'));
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
