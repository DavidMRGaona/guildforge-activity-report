<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use RuntimeException;

/**
 * There is nothing to reopen
 */
final class ReportNotClosedException extends RuntimeException
{
    public static function withId(string $id): self
    {
        return new self("The activity report {$id} is not closed");
    }
}
