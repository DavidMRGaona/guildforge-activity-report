<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use Modules\ActivityReport\Domain\Review\ReviewedActivity;

/**
 * What the board looks for among all the activities of a report
 */
enum ReviewFilter: string
{
    case WithNotice = 'with_notice';

    case Corrected = 'corrected';

    case ByHand = 'by_hand';

    case Hidden = 'hidden';

    /** Whatever was written of one that is no longer shown on its own */
    case Unused = 'unused';

    /**
     * The one chosen; none when it is not offered, as one still chosen when the report was closed
     */
    public static function chosen(mixed $value, bool $isFinal): ?self
    {
        $filter = is_string($value) ? self::tryFrom($value) : null;

        return $filter?->isOffered($isFinal) === true ? $filter : null;
    }

    /**
     * @param  bool  $isFinal  of a closed report, which says less of each
     */
    public function passes(ReviewedActivity $activity, bool $isFinal = false): bool
    {
        return match ($this) {
            self::WithNotice => ! $activity->isHidden && ActivityTexts::notices($activity, $isFinal) !== [],
            // Of one added by hand they are not corrections: it is written whole
            self::Corrected => ! $activity->isByHand() && ($activity->review->corrections->fields() !== [] || $activity->review->corrections->description !== null),
            self::ByHand => $activity->isByHand(),
            self::Hidden => $activity->isHidden,
            self::Unused => $activity->hasUnusedInput(),
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(bool $isFinal = false): array
    {
        $options = [];
        foreach (array_filter(self::cases(), static fn (self $filter): bool => $filter->isOffered($isFinal)) as $filter) {
            $options[$filter->value] = DraftTexts::text('activities.filters.'.$filter->value);
        }

        return $options;
    }

    /**
     * A closed report does not say what is no longer used
     */
    private function isOffered(bool $isFinal): bool
    {
        return ! $isFinal || $this !== self::Unused;
    }
}
