<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Closing;

use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;

/**
 * Why a report cannot be closed yet. Generating it puts an end to any of them. The two that `ofPeriods()`
 * tells also keep it from being printed: what it says is not of the days it is said to be.
 */
enum ClosingBlocker: string
{
    /** It says nothing */
    case NeverGenerated = 'never_generated';

    /** What it says is of other days */
    case PeriodChanged = 'period_changed';

    /** Its period has ended since, and what was done in the meantime is missing */
    case GeneratedBeforeTheEnd = 'generated_before_the_end';

    /** The board changed something its figures need: its different people are only a minimum, lower than what a generation would tell */
    case Outdated = 'outdated';

    /**
     * @param  ReportPeriod|null  $generatedFor  null when it never was
     */
    public static function ofPeriods(?ReportPeriod $generatedFor, ReportPeriod $period): ?self
    {
        return match (true) {
            ! $generatedFor instanceof ReportPeriod => self::NeverGenerated,
            ! $generatedFor->equals($period) => self::PeriodChanged,
            default => null,
        };
    }
}
