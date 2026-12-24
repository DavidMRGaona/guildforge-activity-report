<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

/**
 * The two editions that come out of a report. Stored: values never change.
 */
enum Edition: string
{
    /** For the city council, the register of associations and whoever gives grants */
    case External = 'external';

    /** For the members of the association */
    case Members = 'members';
}
