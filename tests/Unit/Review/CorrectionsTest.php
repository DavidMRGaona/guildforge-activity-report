<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit\Review;

use App\Domain\PeriodActivities\PeriodActivityKind;
use DateTimeImmutable;
use Modules\ActivityReport\Application\DTOs\ActivityByHandDTO;
use Modules\ActivityReport\Application\DTOs\ActivityReviewDTO;
use Modules\ActivityReport\Domain\Exceptions\InvalidCorrectionException;
use Modules\ActivityReport\Domain\Review\CorrectionProblem;
use Modules\ActivityReport\Domain\Review\Corrections;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the board writes, before it is kept
 */
final class CorrectionsTest extends TestCase
{
    public function test_what_is_not_seen_is_dropped(): void
    {
        $corrections = new Corrections("Jor\0nadas\u{202E} de\n\t rol\u{200B}", " Bi\u{0007}blioteca\r\nmunicipal ", "Uno\u{2066}\r\n\r\n\r\n\r\ndos \u{FEFF}\n\ttres\u{0085}");

        $this->assertSame(['Jornadas de rol', 'Biblioteca municipal', "Uno\n\ndos\n\ttres"], [$corrections->title, $corrections->place, $corrections->description]);
    }

    public function test_an_emoji_of_several_is_left_whole(): void
    {
        $this->assertSame('Familia 👩‍👧 y juegos', new Corrections('Familia 👩‍👧 y juegos')->title);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nothing(): array
    {
        return ['spaces' => [" \n\t"], 'zero width' => ["\u{200B}\u{FEFF}"], 'joiners' => ["\u{200D}\u{200C}"], 'direction' => ["\u{202E}\u{2069}"], 'NUL' => ["\0"], 'no-break space' => ["\u{00A0}"], 'broken text' => ["\xB1\x31"]];
    }

    #[DataProvider('nothing')]
    public function test_a_text_that_shows_nothing_is_not_written(string $text): void
    {
        $corrections = new Corrections($text, $text, $text);
        $this->assertSame([null, null, null, []], [$corrections->title, $corrections->place, $corrections->description, $corrections->fields()]);

        $this->assertRefused(CorrectionProblem::WithoutTitle, new Corrections($text), null);
    }

    public function test_one_by_hand_lasts_a_year_at_most(): void
    {
        $title = new Corrections('Curso');
        $this->assertEquals(new DateTimeImmutable('2027-03-20 18:00'), new ActivityByHandDTO(PeriodActivityKind::Event, new DateTimeImmutable('2026-03-20 18:00'), new DateTimeImmutable('2027-03-20 18:00'), new ActivityReviewDTO($title))->endsAt);

        $this->assertRefused(CorrectionProblem::TooLong, $title, '2027-03-20 18:01');
        $this->assertRefused(CorrectionProblem::TooLong, $title, '9999-12-31 00:00');
        $this->assertRefused(CorrectionProblem::EndsBeforeItStarts, $title, '2026-03-20 17:59');
    }

    private function assertRefused(CorrectionProblem $problem, Corrections $values, ?string $endsAt): void
    {
        try {
            new ActivityByHandDTO(PeriodActivityKind::Event, new DateTimeImmutable('2026-03-20 18:00'), $endsAt === null ? null : new DateTimeImmutable($endsAt), new ActivityReviewDTO($values));
            $this->fail('It was accepted');
        } catch (InvalidCorrectionException $refused) {
            $this->assertSame($problem, $refused->problem);
        }
    }
}
