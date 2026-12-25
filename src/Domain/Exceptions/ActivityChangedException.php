<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use RuntimeException;

/**
 * The activity is not the one whoever writes has in front: somebody else wrote about it, added or deleted
 * it, or the report was generated again. Nothing is saved.
 */
final class ActivityChangedException extends RuntimeException
{
    public static function sinceItWasRead(string $activityId): self
    {
        return new self("The activity {$activityId} changed since it was read");
    }
}
