<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit\Texts;

use Closure;
use DateTimeImmutable;
use Modules\ActivityReport\Domain\Exceptions\InvalidTextsException;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use Modules\ActivityReport\Domain\Texts\Signature;
use Modules\ActivityReport\Domain\Texts\TextProblem;
use Modules\ActivityReport\Domain\Texts\TextSection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the board writes of its own in a report: plain text, in the order it chooses
 */
final class BoardTextsTest extends TestCase
{
    public function test_nothing_written_is_nothing(): void
    {
        $texts = new BoardTexts;

        $this->assertSame([null, [], true], [$texts->introduction, $texts->sections, $texts->isEmpty()]);
        $this->assertTrue($texts->signature->isEmpty());
        $this->assertNull(new BoardTexts(" \n\u{200B} ")->introduction);
        foreach ([new BoardTexts('Hola'), new BoardTexts(sections: [new TextSection('Balance', 'Bien')]), new BoardTexts(signature: new Signature(['Presidencia']))] as $written) {
            $this->assertFalse($written->isEmpty());
        }
    }

    /**
     * What looks like HTML is text like any other, and what is not seen is dropped
     */
    public function test_texts_are_plain_and_keep_their_paragraphs(): void
    {
        $texts = new BoardTexts("Uno <b>dos</b>\r\n\r\n\r\n\r\ntres\u{202E}\0", [new TextSection("Balance\ndel\taño", " a\nb ")], new Signature([" Presidencia\n"], "Casa\u{200B} de\ncultura "));

        $this->assertSame("Uno <b>dos</b>\n\ntres", $texts->introduction);
        $this->assertSame(['Balance del año', "a\nb"], [$texts->sections[0]->title, $texts->sections[0]->body]);
        $this->assertSame([['Presidencia'], 'Casa de cultura'], [$texts->signature->roles, $texts->signature->place]);
    }

    public function test_each_section_goes_in_its_editions_in_the_order_written(): void
    {
        $texts = new BoardTexts(sections: [
            new TextSection('Para socios', 'a', inExternal: false),
            new TextSection('Para todos', 'b'),
            new TextSection('Para el ayuntamiento', 'c', inMembers: false),
        ]);

        $titles = static fn (Edition $edition): array => array_column($texts->sectionsIn($edition), 'title');
        $this->assertSame([['Para todos', 'Para el ayuntamiento'], ['Para socios', 'Para todos']], [$titles(Edition::External), $titles(Edition::Members)]);
    }

    public function test_the_longest_allowed_is_allowed(): void
    {
        $long = static fn (int $length): string => str_repeat('á', $length);
        $texts = new BoardTexts(
            $long(BoardTexts::MAX_INTRODUCTION),
            array_fill(0, BoardTexts::MAX_SECTIONS, new TextSection($long(TextSection::MAX_TITLE), $long(TextSection::MAX_BODY))),
            new Signature(array_fill(0, Signature::MAX_ROLES, $long(Signature::MAX_ROLE)), $long(Signature::MAX_PLACE), new DateTimeImmutable('2027-01-15')),
        );

        $this->assertCount(BoardTexts::MAX_SECTIONS, $texts->sections);
    }

    /**
     * Nobody signs, so there is nothing to put a place or a day to
     */
    public function test_a_place_and_a_day_without_who_signs_are_let_go(): void
    {
        $signature = new Signature(['', " \u{200B}"], 'Madrid', new DateTimeImmutable('2027-01-15'));

        $this->assertSame([[], null, null, true], [$signature->roles, $signature->place, $signature->day, $signature->isEmpty()]);
        $this->assertTrue(new BoardTexts(signature: $signature)->isEmpty());
    }

    /**
     * @return array<string, array{Closure(): mixed, TextProblem, string}>
     */
    public static function whatIsRefused(): array
    {
        $long = static fn (int $most): string => str_repeat('á', $most + 1);

        return [
            'a long introduction' => [static fn () => new BoardTexts($long(BoardTexts::MAX_INTRODUCTION)), TextProblem::TooLong, 'introduction'],
            'too many sections' => [static fn () => new BoardTexts(sections: array_fill(0, BoardTexts::MAX_SECTIONS + 1, new TextSection('a', 'b'))), TextProblem::TooMany, 'sections'],
            'a section without title' => [static fn () => new TextSection("\u{200B}", 'b'), TextProblem::Missing, 'title'],
            'a section without text' => [static fn () => new TextSection('a', " \n "), TextProblem::Missing, 'body'],
            'a long title' => [static fn () => new TextSection($long(TextSection::MAX_TITLE), 'b'), TextProblem::TooLong, 'title'],
            'a long text' => [static fn () => new TextSection('a', $long(TextSection::MAX_BODY)), TextProblem::TooLong, 'body'],
            'a section in no edition' => [static fn () => new TextSection('a', 'b', false, false), TextProblem::NoEdition, 'editions'],
            'too many roles' => [static fn () => new Signature(array_fill(0, Signature::MAX_ROLES + 1, 'a')), TextProblem::TooMany, 'signature_roles'],
            'a long role' => [static fn () => new Signature([$long(Signature::MAX_ROLE)]), TextProblem::TooLong, 'signature_roles'],
            'a long place' => [static fn () => new Signature(['a'], $long(Signature::MAX_PLACE)), TextProblem::TooLong, 'signature_place'],
        ];
    }

    /**
     * @param  Closure(): mixed  $write
     */
    #[DataProvider('whatIsRefused')]
    public function test_what_cannot_be_is_refused_on_its_field(Closure $write, TextProblem $problem, string $field): void
    {
        try {
            $write();
        } catch (InvalidTextsException $refused) {
            $this->assertSame([$problem, $field], [$refused->problem, $refused->field]);

            return;
        }

        $this->fail('It was written');
    }

    public function test_roles_left_blank_are_no_roles(): void
    {
        $this->assertSame(['Presidencia', 'Secretaría'], new Signature(['Presidencia', '', 'Secretaría'])->roles);
        $this->assertTrue(new Signature(['', ' '])->isEmpty());
    }

    public function test_a_section_has_a_place_among_the_others(): void
    {
        try {
            BoardTexts::ofSections([['title' => 'a', 'body' => 'b', 'inExternal' => true, 'inMembers' => true], ['title' => '', 'body' => 'b', 'inExternal' => true, 'inMembers' => true]]);
            $this->fail('It was written');
        } catch (InvalidTextsException $refused) {
            $this->assertSame([TextProblem::Missing, 'title', 1], [$refused->problem, $refused->field, $refused->section]);
        }
    }
}
