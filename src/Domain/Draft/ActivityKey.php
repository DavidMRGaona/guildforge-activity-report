<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * Which activity of the web this is: its source and its id there. It never changes from one
 * generation to the next, so whatever the board writes about an activity can hang from it.
 */
final readonly class ActivityKey
{
    /**
     * The source of the activities the board adds. The ones of the web are `<module>.<thing>`, so none
     * is ever this one.
     */
    public const string BY_HAND = 'manual';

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

    public function isByHand(): bool
    {
        return $this->source === self::BY_HAND;
    }

    /**
     * The module its source belongs to, which the source starts with
     */
    public function module(): string
    {
        return strstr($this->source, '.', true) ?: $this->source;
    }

    /**
     * What it is whatever its module gives it as: a game that joins a campaign becomes one of its sessions,
     * from another source and with the id it had
     */
    public function thing(): string
    {
        return $this->module().' '.$this->id;
    }
}
