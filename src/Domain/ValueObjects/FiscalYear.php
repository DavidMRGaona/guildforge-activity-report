<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\ValueObjects;

use Modules\ActivityReport\Domain\Exceptions\InvalidFiscalYearException;

/**
 * What the board calls the year of a report: «2026», «2026-2027», «Curso 2026-2027»…
 */
final readonly class FiscalYear
{
    public const int MAX_LENGTH = 50;

    private function __construct(public string $value) {}

    /**
     * @throws InvalidFiscalYearException when it is blank, too long or not a single line of text
     */
    public static function of(string $value): self
    {
        $value = mb_trim($value);

        if ($value === '' || mb_strlen($value) > self::MAX_LENGTH || preg_match('/\p{C}/u', $value) !== 0) {
            throw InvalidFiscalYearException::create();
        }

        return new self($value);
    }
}
