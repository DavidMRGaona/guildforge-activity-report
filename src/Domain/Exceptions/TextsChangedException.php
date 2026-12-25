<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use RuntimeException;

/**
 * Somebody else wrote the texts of the report since whoever writes them read them
 */
final class TextsChangedException extends RuntimeException
{
    public static function sinceTheyWereRead(string $reportId): self
    {
        return new self("The texts of the activity report {$reportId} changed since they were read");
    }
}
