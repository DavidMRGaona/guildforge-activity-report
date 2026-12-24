<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use App\Domain\PeriodActivities\PeriodActivityKind;
use Illuminate\Database\Eloquent\Builder;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;

/**
 * The sections the activities of a report are looked at in. Each activity is in one and only one.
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

    public static function of(ActivityReportActivityModel $activity): self
    {
        return match (true) {
            ! $activity->state->counts() => self::Apart,
            $activity->parent_id !== null => self::Within,
            default => self::ofKind($activity->kind),
        };
    }

    /**
     * @param  Builder<ActivityReportActivityModel>  $activities
     * @return Builder<ActivityReportActivityModel>
     */
    public function only(Builder $activities): Builder
    {
        $counting = array_values(array_filter(ActivityState::cases(), static fn (ActivityState $state): bool => $state->counts()));

        if ($this === self::Apart) {
            return $activities->whereNotIn('state', $counting);
        }

        $activities->whereIn('state', $counting);

        if ($this === self::Within) {
            return $activities->whereNotNull('parent_id');
        }

        return $activities->whereNull('parent_id')
            ->whereIn('kind', array_values(array_filter(PeriodActivityKind::cases(), fn (PeriodActivityKind $kind): bool => self::ofKind($kind) === $this)));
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

    private static function ofKind(PeriodActivityKind $kind): self
    {
        return match ($kind) {
            PeriodActivityKind::Event => self::Events,
            PeriodActivityKind::Tournament => self::Tournaments,
            PeriodActivityKind::CampaignSession => self::Campaigns,
            PeriodActivityKind::GameSession => self::Games,
        };
    }
}
