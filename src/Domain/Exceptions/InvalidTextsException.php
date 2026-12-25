<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Exceptions;

use InvalidArgumentException;
use Modules\ActivityReport\Domain\Texts\TextProblem;

/**
 * A text the board wrote cannot be right. `field` is the one it is about and `section` its section, from 0.
 */
final class InvalidTextsException extends InvalidArgumentException
{
    private function __construct(
        public readonly TextProblem $problem,
        public readonly string $field,
        public readonly ?int $section = null,
    ) {
        parent::__construct("The {$field} of the texts cannot be written like that: {$problem->value}");
    }

    public static function because(TextProblem $problem, string $field): self
    {
        return new self($problem, $field);
    }

    public function inSection(int $section): self
    {
        return new self($this->problem, $this->field, $section);
    }
}
