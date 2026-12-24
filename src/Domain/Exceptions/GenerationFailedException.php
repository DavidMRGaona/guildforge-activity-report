<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A try to generate a report that failed. The queue keeps the whole exception of a failed job, so
 * this one carries neither the message nor the exception it comes from, which might name an account:
 * only its class and where it was thrown.
 */
final class GenerationFailedException extends RuntimeException
{
    public static function because(Throwable $cause): self
    {
        return $cause instanceof self ? $cause : new self(sprintf(
            'The activity report could not be generated: %s at %s:%d',
            $cause::class,
            basename($cause->getFile()),
            $cause->getLine(),
        ));
    }

    public static function periodChanged(): self
    {
        return new self('The period of the activity report changed while it was generated');
    }
}
