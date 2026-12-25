<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use Modules\ActivityReport\Domain\Review\Edition;

/**
 * A campaign that had sessions in the period: how many, how many of them were held in an event of the
 * report, and at least how many different people played them. The ones with an account are told apart
 * in members, non-members and those of whom it is not known, on the last session each one played; of
 * people without one only how many times they came is known: `guestAttendances`, and apart from them
 * `unidentifiedAttendances`, the ones nobody can identify. Its people are null when nothing is known of
 * them. Each edition has its own, since a session may go only in one.
 */
final readonly class CampaignFigures
{
    public function __construct(
        public string $source,
        public string $campaignId,
        public string $title,
        public int $sessions,
        public int $sessionsInEvents,
        public ?int $players,
        public ?int $members,
        public ?int $nonMembers,
        public ?int $noData,
        public ?int $guestAttendances,
        public ?int $unidentifiedAttendances,
        public bool $partial = false,
        public Edition $edition = Edition::Members,
    ) {}

    /**
     * Once its sessions are no longer the ones its players were told apart in: how many at least
     */
    public function withPlayersAtLeast(?int $players): self
    {
        return clone ($this, [
            'players' => $players,
            'members' => null,
            'nonMembers' => null,
            'noData' => null,
            'guestAttendances' => null,
            'unidentifiedAttendances' => null,
            'partial' => $players !== null,
        ]);
    }

    /**
     * The same, of sessions that could not be read again
     */
    public function kept(): self
    {
        return clone ($this, ['partial' => $this->players !== null]);
    }
}
