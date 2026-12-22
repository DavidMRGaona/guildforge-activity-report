<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use RuntimeException;

final class ActivityReportNotFoundException extends RuntimeException
{
    public static function withId(string $id): self
    {
        return new self("There is no activity report {$id}");
    }
}
