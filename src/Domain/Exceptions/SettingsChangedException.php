<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use RuntimeException;

final class SettingsChangedException extends RuntimeException
{
    public static function sinceTheyWereRead(): self
    {
        return new self('The settings of the activity reports changed since they were read');
    }
}
