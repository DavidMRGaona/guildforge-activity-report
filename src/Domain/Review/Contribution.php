<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

/**
 * What an activity adds to the figures that cannot be worked out again from the rest, in an edition:
 * its attendees and the least different people among them, its volunteers, and its players when it is a
 * session of a campaign. Null adds nothing. The one of the last generation is kept with the activity, so
 * what was hidden, corrected or added since is known by comparing it.
 */
final readonly class Contribution
{
    public function __construct(
        public ?int $people = null,
        public ?int $least = null,
        public ?int $volunteers = null,
        public ?int $players = null,
    ) {}

    /**
     * @param  array<array-key, mixed>  $stored
     */
    public static function fromArray(array $stored): self
    {
        $figure = static fn (string $key): ?int => is_int($stored[$key] ?? null) ? $stored[$key] : null;

        return new self($figure('people'), $figure('least'), $figure('volunteers'), $figure('players'));
    }

    /**
     * @return array<string, int>
     */
    public function toArray(): array
    {
        return array_filter(['people' => $this->people, 'least' => $this->least, 'volunteers' => $this->volunteers, 'players' => $this->players], is_int(...));
    }

    public function hasSamePeople(self $other): bool
    {
        return [$this->people, $this->least] === [$other->people, $other->least];
    }
}
