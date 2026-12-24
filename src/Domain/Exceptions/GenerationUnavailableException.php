<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use RuntimeException;

/**
 * The report cannot be generated now, whatever its status: it stays as it was
 */
final class GenerationUnavailableException extends RuntimeException
{
    private function __construct(string $message, public readonly bool $impersonating)
    {
        parent::__construct($message);
    }

    /**
     * Nothing is saved nor queued while an administrator acts as somebody else
     */
    public static function whileImpersonating(): self
    {
        return new self('An activity report is not generated while impersonating', true);
    }

    public static function notQueued(): self
    {
        return new self('The generation of the activity report could not be queued', false);
    }
}
