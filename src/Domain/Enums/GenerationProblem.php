<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Enums;

/**
 * Why the last generation of a report gave up. Stored: values never change.
 */
enum GenerationProblem: string
{
    /** It was tried and failed */
    case Failed = 'failed';
    /** It started and never ended: whatever was running it stopped without a word */
    case Interrupted = 'interrupted';
    /** Nothing ever started it */
    case NeverStarted = 'never_started';
    /** The settings stored are no good, so it was not even tried */
    case Settings = 'settings';
}
