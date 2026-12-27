<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use InvalidArgumentException;
use Modules\ActivityReport\Domain\Settings\SettingsProblem;

final class InvalidSettingsException extends InvalidArgumentException
{
    private function __construct(public readonly SettingsProblem $problem)
    {
        parent::__construct(sprintf('The settings of the activity reports cannot be like that: %s', $problem->value));
    }

    public static function because(SettingsProblem $problem): self
    {
        return new self($problem);
    }
}
