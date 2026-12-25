<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use DateTimeImmutable;

/**
 * What the web answered, split by the moment the report is generated: the activities that had already
 * started, and the ones still to come, which are only counted.
 */
final readonly class WebReading
{
    /** @var array<string, true> */
    private array $read;

    /**
     * @param  list<string>  $readSources  the ones that answered: only they can say that something is gone
     * @param  list<ReadActivity>  $started
     * @param  list<ActivityFacts>  $upcoming
     * @param  DateTimeImmutable  $from  start of the period, included
     * @param  DateTimeImmutable  $until  its end, left out
     * @param  list<string>  $participantModules  the ones that run and tell who took part in an event
     */
    public function __construct(
        array $readSources,
        public array $started,
        public array $upcoming,
        public DateTimeImmutable $from,
        public DateTimeImmutable $until,
        public array $participantModules = [],
    ) {
        $this->read = array_fill_keys($readSources, true);
    }

    public function answered(string $source): bool
    {
        return isset($this->read[$source]);
    }

    /**
     * Whether another source of the same module gives now the thing an activity was. A game that joins a
     * campaign becomes one of its sessions, with the id it had.
     */
    public function givesAsAnotherKind(ActivityKey $key): bool
    {
        return array_any(
            [...array_map(static fn (ReadActivity $activity): ActivityFacts => $activity->facts, $this->started), ...$this->upcoming],
            static fn (ActivityFacts $facts): bool => $facts->key->id === $key->id && $facts->key->source !== $key->source && $facts->key->module() === $key->module(),
        );
    }

    /**
     * Whether any of the sources that could give it as something else answered
     */
    public function answeredOfAnotherKind(ActivityKey $key): bool
    {
        return array_any(array_keys($this->read), static fn (string $source): bool => $source !== $key->source && new ActivityKey($source, $key->id)->module() === $key->module());
    }

    public function covers(DateTimeImmutable $instant): bool
    {
        return $instant >= $this->from && $instant < $this->until;
    }
}
