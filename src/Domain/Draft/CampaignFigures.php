<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * A campaign that had sessions in the period: how many, how many of them were held in an event of the
 * report, and at least how many different people played them. The ones with an account are told apart
 * in members, non-members and those of whom it is not known, on the last session each one played; of
 * people without one only how many times they came is known: `guestAttendances`, and apart from them
 * `unidentifiedAttendances`, the ones nobody can identify. Its people are null when nothing is known of
 * them.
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
    ) {}
}
