<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

/**
 * Where an activity was when the board last wrote about it, to tell later that it is no longer shown
 * there. Stored: values never change.
 */
enum Placement: string
{
    case OnItsOwn = 'on_its_own';

    case Within = 'within';

    /** It did not count */
    case Apart = 'apart';
}
