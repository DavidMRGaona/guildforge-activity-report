<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use InvalidArgumentException;

final class InvalidReportPeriodException extends InvalidArgumentException
{
    public static function unreadableDay(): self
    {
        return new self('A day of the period is written as Y-m-d');
    }

    public static function endsBeforeItStarts(): self
    {
        return new self('The period ends before it starts');
    }
}
