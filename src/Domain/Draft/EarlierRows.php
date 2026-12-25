<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * The rows a report had before it is generated again
 */
final readonly class EarlierRows
{
    /**
     * @param  array<string, ReportActivity>  $byKey
     * @param  array<string, list<ReportActivity>>  $byThing  whatever the web gave it as
     */
    private function __construct(
        public array $byKey,
        private array $byThing,
    ) {}

    /**
     * @param  iterable<ReportActivity>  $activities
     */
    public static function of(iterable $activities): self
    {
        $byKey = $byThing = [];
        foreach ($activities as $activity) {
            $byKey[$activity->facts->key->value()] = $activity;
            $byThing[$activity->facts->key->thing()][] = $activity;
        }

        return new self($byKey, $byThing);
    }

    /**
     * What the report had of a thing: its own row, or the one it had while the web gave it as something
     * else, when that is the one that was alive or the only one there is
     */
    public function ofTheSame(ActivityKey $key): ?ReportActivity
    {
        $own = $this->byKey[$key->value()] ?? null;

        if ($own instanceof ReportActivity && $own->state !== ActivityState::Gone) {
            return $own;
        }

        $rows = $this->byThing[$key->thing()] ?? [];

        return array_find($rows, static fn (ReportActivity $activity): bool => $activity->state !== ActivityState::Gone) ?? $own ?? array_last($rows);
    }
}
