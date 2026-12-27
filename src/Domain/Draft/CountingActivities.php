<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use Modules\ActivityReport\Domain\Review\BoardReview;

/**
 * Which activities are the ones of the report: what the web gives or could not be asked about, and what is
 * gone and the board keeps, unless another row tells the same thing. The one place where it is decided, for
 * a generation and for whoever looks at it later: if they did not agree, what was just generated would ask
 * to be generated again, and for ever.
 */
final readonly class CountingActivities
{
    /**
     * @param  array<string, ReportActivity>  $byKey  the ones that count
     * @param  array<string, true>  $replaced  by key, the ones that are gone because the same thing has another row
     */
    private function __construct(
        public array $byKey,
        public array $replaced,
    ) {}

    /**
     * A game that joined a campaign is one of its sessions now, wherever the period leaves that one; or it will
     * be: one still to come has no row, and the generation says so (`isReplaced`), as it does of whatever it
     * reads as something else.
     *
     * @param  array<string, ReportActivity>  $activities  by key
     * @param  array<string, BoardReview>  $reviews  by key
     */
    public static function among(array $activities, array $reviews): self
    {
        $alive = [];
        foreach ($activities as $activity) {
            if ($activity->state !== ActivityState::Gone) {
                $alive[$activity->facts->key->thing()] = true;
            }
        }

        $counting = $replaced = [];
        foreach ($activities as $key => $activity) {
            $isGone = $activity->state === ActivityState::Gone;

            if ($isGone && ($activity->isReplaced || isset($alive[$activity->facts->key->thing()]))) {
                $replaced[$key] = true;
            } elseif ($activity->state->counts() || ($isGone && ($reviews[$key] ?? null)?->isKept === true)) {
                $counting[$key] = $activity;
            }
        }

        return new self($counting, $replaced);
    }
}
