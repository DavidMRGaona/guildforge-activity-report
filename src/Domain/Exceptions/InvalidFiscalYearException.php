<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use InvalidArgumentException;

final class InvalidFiscalYearException extends InvalidArgumentException
{
    public static function create(): self
    {
        return new self('A fiscal year is a short text on one line');
    }
}
