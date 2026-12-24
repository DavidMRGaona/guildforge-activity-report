<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * Which activity of the web this is: its source and its id there. It never changes from one
 * generation to the next, so whatever the board writes about an activity can hang from it.
 */
final readonly class ActivityKey
{
    public function __construct(
        public string $source,
        public string $id,
    ) {}

    /**
     * To index by it: a source has no spaces
     */
    public function value(): string
    {
        return $this->source.' '.$this->id;
    }

    /**
     * The module its source belongs to, which the source starts with
     */
    public function module(): string
    {
        return strstr($this->source, '.', true) ?: $this->source;
    }
}
