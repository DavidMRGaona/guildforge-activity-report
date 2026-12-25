<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use App\Domain\PeriodActivities\PeriodActivityKind;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;

/**
 * The sections the activities of a report are looked at in. Each activity is in one of them, unless it is
 * hidden, and every one is in the last.
 */
enum ActivitySection: string
{
    case Events = 'events';

    case Tournaments = 'tournaments';

    case Campaigns = 'campaigns';

    case Games = 'games';

    /** Shown within another one, whose attendance already has its people */
    case Within = 'within';

    /** Kept to be looked at, without adding to the totals */
    case Apart = 'apart';

    /** The hidden ones too: where the filters look */
    case All = 'all';

    public function holds(ReviewedActivity $activity): bool
    {
        return $this === self::All || $this === self::of($activity);
    }

    public function label(): string
    {
        return DraftTexts::text('activities.tabs.'.$this->value);
    }

    /**
     * The four kinds of activity always show, also empty: that there were none is worth knowing
     */
    public function showsEmpty(): bool
    {
        return $this !== self::Within && $this !== self::Apart;
    }

    private static function of(ReviewedActivity $activity): self
    {
        return match (true) {
            $activity->isHidden => self::All,
            ! $activity->counts => self::Apart,
            ! $activity->isOnItsOwn() => self::Within,
            default => match ($activity->facts->kind) {
                PeriodActivityKind::Event => self::Events,
                PeriodActivityKind::Tournament => self::Tournaments,
                PeriodActivityKind::CampaignSession => self::Campaigns,
                PeriodActivityKind::GameSession => self::Games,
            },
        };
    }
}
