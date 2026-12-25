<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use RuntimeException;

/**
 * The report is not the one whoever closes it had in front: somebody changed or generated it since
 */
final class ReportChangedException extends RuntimeException
{
    public static function sinceItWasRead(string $id): self
    {
        return new self("The activity report {$id} changed since it was read");
    }
}
