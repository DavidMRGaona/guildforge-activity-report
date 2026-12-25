<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use InvalidArgumentException;
use Modules\ActivityReport\Domain\Review\CorrectionProblem;

/**
 * What the board wrote of an activity cannot be right
 */
final class InvalidCorrectionException extends InvalidArgumentException
{
    private function __construct(public readonly CorrectionProblem $problem)
    {
        parent::__construct("The activity cannot be written like that: {$problem->value}");
    }

    public static function because(CorrectionProblem $problem): self
    {
        return new self($problem);
    }
}
