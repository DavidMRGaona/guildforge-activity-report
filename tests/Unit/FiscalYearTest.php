<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit;

use Modules\ActivityReport\Domain\Exceptions\InvalidFiscalYearException;
use Modules\ActivityReport\Domain\ValueObjects\FiscalYear;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FiscalYearTest extends TestCase
{
    public function test_it_is_any_short_text_trimmed(): void
    {
        $this->assertSame('Curso 2026-2027', FiscalYear::of("\u{00A0} Curso 2026-2027 ")->value);
        $this->assertSame(FiscalYear::MAX_LENGTH, mb_strlen(FiscalYear::of(str_repeat('ñ', FiscalYear::MAX_LENGTH))->value));
    }

    /**
     * There may be one stored, and a report that cannot be read would be worse
     */
    public function test_a_separator_of_lines_or_paragraphs_is_a_space(): void
    {
        $this->assertSame('2026 2027 2028', FiscalYear::of("2026\u{2028}2027\u{2029}2028\u{2028}")->value);
    }

    #[DataProvider('refused')]
    public function test_it_refuses_what_cannot_name_a_year(string $value): void
    {
        $this->expectException(InvalidFiscalYearException::class);
        FiscalYear::of($value);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refused(): array
    {
        return [
            'blank' => [''],
            'only spaces, Unicode ones too' => [" \u{00A0}\u{2003}"],
            'too long' => [str_repeat('a', FiscalYear::MAX_LENGTH + 1)],
            'a line break inside' => ["2026\n2027"],
            'a control character' => ["2026\x07"],
        ];
    }
}
