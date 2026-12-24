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
    /** Nobody is known, but there are modules that do not run and may have had people in the event */
    case NobodyFound = 'nobody_found';
    /** Who attended the event could not be read */
    case Unreadable = 'unreadable';
    /** It could not be read either, and the figure is the one of an earlier generation */
    case Earlier = 'earlier';
    /** Fewer people than before, and a module that could tell some does not run: the figure is the last one with it */
    case ModuleMissing = 'module_missing';
}
