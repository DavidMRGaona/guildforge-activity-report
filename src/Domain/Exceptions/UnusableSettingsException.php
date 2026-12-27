<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use RuntimeException;

/**
 * What is stored as settings is no good: nothing is created nor generated with the defaults in its place,
 * because nobody would notice. It says nothing of what is stored.
 */
final class UnusableSettingsException extends RuntimeException
{
    public static function create(): self
    {
        return new self('The stored settings of the activity reports cannot be used');
    }
}
