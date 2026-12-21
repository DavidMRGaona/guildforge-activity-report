<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use Modules\ActivityReport\Domain\Entities\ActivityReport;
use RuntimeException;

/**
 * Another report already covers some day of the period
 */
final class PeriodOverlapsException extends RuntimeException
{
    private function __construct(public readonly ActivityReport $other)
    {
        parent::__construct("The period overlaps the activity report {$other->id}");
    }

    public static function with(ActivityReport $other): self
    {
        return new self($other);
    }
}
