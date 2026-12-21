<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use Modules\ActivityReport\Domain\Enums\ReportStatus;
use RuntimeException;

/**
 * The report's status does not allow the change
 */
final class ReportLockedException extends RuntimeException
{
    private function __construct(public readonly ReportStatus $status)
    {
        parent::__construct("The activity report cannot be changed while it is {$status->value}");
    }

    public static function whileItIs(ReportStatus $status): self
    {
        return new self($status);
    }
}
