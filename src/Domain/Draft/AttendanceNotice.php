<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * What has to be said about an attendance. Stored: values never change.
 */
enum AttendanceNotice: string
{
    /** Its source does not know who attended */
    case NotKnown = 'not_known';
    /** An event nobody registered for on the web: it may not use registrations, so it is no 0 */
    case NobodyRecorded = 'nobody_recorded';
    /** Who attended the event could not be read */
    case Unreadable = 'unreadable';
    /** It could not be read either, and the figure is the one of an earlier generation */
    case Earlier = 'earlier';
}
