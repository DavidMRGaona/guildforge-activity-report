<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * What became of an activity of the report the last time it was generated. Stored: values never
 * change. A regeneration never deletes one; whoever reads the report sees why it does not count. Closing the
 * report deletes the ones the last generation was told that are gone and the board does not keep.
 */
enum ActivityState: string
{
    /** The web gave it the last time */
    case Current = 'current';
    /** Its source could not be asked the last time: it stays as it was */
    case Kept = 'kept';
    /** Its source was read and no longer gives it: cancelled, deleted, hidden or moved to other dates */
    case Gone = 'gone';
    /** It was put off to a day still to come */
    case Upcoming = 'upcoming';
    /** The report's period was changed and leaves it out */
    case OutOfPeriod = 'out_of_period';

    /**
     * Whether it is one of the activities of the report. The others stay to be looked at, and add
     * nothing to its totals.
     */
    public function counts(): bool
    {
        return $this === self::Current || $this === self::Kept;
    }
}
