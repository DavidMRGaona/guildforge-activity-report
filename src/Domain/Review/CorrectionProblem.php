<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

/**
 * Why what the board wrote of an activity is refused
 */
enum CorrectionProblem: string
{
    /** Some of members, non-members and no data were written, and not the three */
    case IncompleteSplit = 'incomplete_split';

    /** The three do not add up to the attendees */
    case SplitDoesNotAddUp = 'split_does_not_add_up';

    /** The three were written without the attendees */
    case SplitWithoutTotal = 'split_without_total';

    case Negative = 'negative';

    case WithoutTitle = 'without_title';

    case NoEdition = 'no_edition';

    case OutOfPeriod = 'out_of_period';

    case StillToCome = 'still_to_come';

    case EndsBeforeItStarts = 'ends_before_it_starts';

    case TooLong = 'too_long';

    /** A price with fractions of a cent */
    case PriceDecimals = 'price_decimals';
}
