<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use Modules\ActivityReport\Domain\Closing\ClosingBlocker;
use RuntimeException;

/**
 * The report cannot be closed, printed nor downloaded until it is generated
 */
final class ReportNotReadyException extends RuntimeException
{
    private function __construct(public readonly ClosingBlocker $blocker)
    {
        parent::__construct("The activity report is not ready yet: {$blocker->value}");
    }

    public static function because(ClosingBlocker $blocker): self
    {
        return new self($blocker);
    }
}
