<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * A campaign that had sessions in the period: how many, how many of them were held in an event of the
 * report, and at least how many different people played them. Who was a member is told on the last
 * session each one played. Its people are null when nothing is known of them.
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
        public bool $partial = false,
    ) {}
}
