<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Editions;

use Modules\ActivityReport\Domain\Draft\CampaignFigures;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;

/**
 * A campaign as an edition tells it, in one line
 */
final readonly class PublishedCampaign
{
    /**
     * @param  int  $sessionsInEvents  of them, the ones whose people are counted in an event
     * @param  bool  $isPlayersMinimum  there may have been more: whoever has no account cannot be told apart
     *                                  from one session to another
     * @param  int|null  $members  of the players; null with the other two unless everybody was told apart
     */
    private function __construct(
        public string $title,
        public int $sessions,
        public int $sessionsInEvents,
        public ?int $players,
        public bool $isPlayersMinimum,
        public ?int $members,
        public ?int $nonMembers,
        public ?int $noData,
        public bool $hasRegistrations,
    ) {}

    /**
     * @param  list<ReviewedActivity>  $sessions
     */
    public static function of(CampaignFigures $figures, array $sessions): self
    {
        $isMinimum = $figures->players !== null && ($figures->partial || (int) $figures->guestAttendances + (int) $figures->unidentifiedAttendances > 0);
        $areToldApart = ! $isMinimum && $figures->members !== null && $figures->players > 0 && $figures->noData !== $figures->players;

        return new self(
            title: $figures->title,
            sessions: $figures->sessions,
            sessionsInEvents: $figures->sessionsInEvents,
            players: $figures->players,
            isPlayersMinimum: $isMinimum,
            members: $areToldApart ? $figures->members : null,
            nonMembers: $areToldApart ? $figures->nonMembers : null,
            noData: $areToldApart ? $figures->noData : null,
            hasRegistrations: array_any($sessions, static fn (ReviewedActivity $session): bool => HowCounted::of($session) === HowCounted::Registered),
        );
    }
}
