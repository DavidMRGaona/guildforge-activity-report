<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Editions;

use DateTimeZone;
use Modules\ActivityReport\Domain\Review\AttendanceSum;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;

/**
 * The games of no event and no campaign, told together. Their attendances are added up by ReviewedDraft;
 * here the games are only counted.
 */
final readonly class LooseGames
{
    private const int NAMED = 5;

    /**
     * @param  int  $systems  how many different ones, of the games that say theirs
     * @param  int  $withoutSystem  how many games do not say theirs
     * @param  array<string, int>  $byMonth  by `Y-m`, only the ones with games
     * @param  list<array{name: string, games: int}>  $mostPlayed
     */
    private function __construct(
        public AttendanceSum $sum,
        public int $systems,
        public int $withoutSystem,
        public array $byMonth,
        public array $mostPlayed,
        public bool $hasRegistrations,
    ) {}

    /**
     * @param  list<ReviewedActivity>  $games
     * @param  DateTimeZone  $zone  where people see the dates
     */
    public static function of(array $games, AttendanceSum $sum, DateTimeZone $zone): self
    {
        $byMonth = $systems = [];

        foreach ($games as $game) {
            $month = $game->facts->startsAt->setTimezone($zone)->format('Y-m');
            $byMonth[$month] = ($byMonth[$month] ?? 0) + 1;
            $name = (string) $game->facts->gameSystemName;

            if ($name !== '') {
                $system = $game->facts->gameSystemId ?? $name;
                $systems[$system] = ['name' => $name, 'games' => ($systems[$system]['games'] ?? 0) + 1];
            }
        }

        ksort($byMonth);
        $mostPlayed = array_values($systems);
        usort($mostPlayed, static fn (array $a, array $b): int => [$b['games'], $a['name']] <=> [$a['games'], $b['name']]);

        return new self(
            $sum,
            count($systems),
            count($games) - array_sum(array_column($systems, 'games')),
            $byMonth,
            array_slice($mostPlayed, 0, self::NAMED),
            array_any($games, static fn (ReviewedActivity $game): bool => HowCounted::of($game) === HowCounted::Registered),
        );
    }
}
