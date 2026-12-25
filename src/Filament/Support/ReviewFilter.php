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

    public function passes(ReviewedActivity $activity): bool
    {
        return match ($this) {
            self::WithNotice => ! $activity->isHidden && ActivityTexts::notices($activity) !== [],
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
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $filter) {
            $options[$filter->value] = DraftTexts::text('activities.filters.'.$filter->value);
        }

        return $options;
    }
}
