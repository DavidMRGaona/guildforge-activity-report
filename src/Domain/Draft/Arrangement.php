<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use App\Domain\PeriodActivities\PeriodActivityKind;

/**
 * Which activities are shown within another one, so nobody is counted twice:
 *
 * - A game, a session or a tournament of an event that is in the report goes within the event.
 * - An event that only holds one tournament is the same activity as the tournament, and it is shown as
 *   the tournament: the event goes within it.
 * - When the event is not in the report, whatever it holds stands on its own.
 */
final readonly class Arrangement
{
    /**
     * @param  array<string, ActivityKey>  $parents  by the key of the one within
     * @param  array<string, list<ActivityKey>>  $within  by the key of the one that holds them
     */
    private function __construct(
        private array $parents,
        private array $within,
    ) {}

    /**
     * @param  iterable<ActivityFacts>  $activities  the ones of the report, each once
     */
    public static function of(iterable $activities): self
    {
        $events = [];
        $held = [];

        foreach ($activities as $activity) {
            if ($activity->kind === PeriodActivityKind::Event) {
                $events[$activity->key->id] = $activity->key;
            } elseif ($activity->eventId !== null) {
                $held[$activity->eventId][] = $activity;
            }
        }

        $parents = [];
        $within = [];

        foreach (array_intersect_key($held, $events) as $eventId => $activitiesOfEvent) {
            $event = $events[$eventId];
            $only = count($activitiesOfEvent) === 1 ? $activitiesOfEvent[0] : null;

            if ($only instanceof ActivityFacts && $only->kind === PeriodActivityKind::Tournament) {
                $parents[$event->value()] = $only->key;
                $within[$only->key->value()] = [$event];

                continue;
            }

            foreach ($activitiesOfEvent as $activity) {
                $parents[$activity->key->value()] = $event;
                $within[$event->value()][] = $activity->key;
            }
        }

        return new self($parents, $within);
    }

    public function parentOf(ActivityKey $key): ?ActivityKey
    {
        return $this->parents[$key->value()] ?? null;
    }

    /**
     * @return list<ActivityKey>
     */
    public function within(ActivityKey $key): array
    {
        return $this->within[$key->value()] ?? [];
    }
}
