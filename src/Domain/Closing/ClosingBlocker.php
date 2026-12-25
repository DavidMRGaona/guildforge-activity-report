<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Closing;

/**
 * Why a report cannot be closed yet. Generating it puts an end to any of them.
 */
enum ClosingBlocker: string
{
    /** It says nothing */
    case NeverGenerated = 'never_generated';

    /** What it says is of other days */
    case PeriodChanged = 'period_changed';

    /** Its period has ended since, and what was done in the meantime is missing */
    case GeneratedBeforeTheEnd = 'generated_before_the_end';

    /** Its different people are only a minimum, lower than what a generation would tell */
    case Outdated = 'outdated';
}
