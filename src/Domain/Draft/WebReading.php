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
     */
    public function __construct(
        array $readSources,
        public array $started,
        public array $upcoming,
        public DateTimeImmutable $from,
        public DateTimeImmutable $until,
    ) {
        $this->read = array_fill_keys($readSources, true);
    }

    public function answered(string $source): bool
    {
        return isset($this->read[$source]);
    }

    public function covers(DateTimeImmutable $instant): bool
    {
        return $instant >= $this->from && $instant < $this->until;
    }
}
