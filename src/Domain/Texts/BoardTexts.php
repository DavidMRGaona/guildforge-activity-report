<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Texts;

use Modules\ActivityReport\Domain\Exceptions\InvalidTextsException;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Text\PlainText;

/**
 * What the board writes of its own in a report, whole: the introduction, which goes in both editions, its
 * sections in the order it wants them, and who signs. A generation neither reads nor writes any of it.
 * `revision` tells one version from the next, so nobody writes over one they have not seen.
 *
 * What is stored is read through here too, so no limit is ever lowered: a closed report would stop opening.
 */
final readonly class BoardTexts
{
    public const int MAX_INTRODUCTION = 5_000;

    public const int MAX_SECTIONS = 20;

    public ?string $introduction;

    /**
     * @param  list<TextSection>  $sections
     *
     * @throws InvalidTextsException
     */
    public function __construct(
        ?string $introduction = null,
        public array $sections = [],
        public Signature $signature = new Signature,
        public int $revision = 0,
    ) {
        $this->introduction = PlainText::paragraphs($introduction);

        if (mb_strlen((string) $this->introduction) > self::MAX_INTRODUCTION) {
            throw InvalidTextsException::because(TextProblem::TooLong, 'introduction');
        }

        if (count($sections) > self::MAX_SECTIONS) {
            throw InvalidTextsException::because(TextProblem::TooMany, 'sections');
        }
    }

    /**
     * Each one as it was written, telling which one cannot be right
     *
     * @param  list<array{title: string, body: string, inExternal: bool, inMembers: bool}>  $written
     * @return list<TextSection>
     *
     * @throws InvalidTextsException
     */
    public static function ofSections(array $written): array
    {
        $sections = [];
        foreach ($written as $place => $section) {
            try {
                $sections[] = new TextSection($section['title'], $section['body'], $section['inExternal'], $section['inMembers']);
            } catch (InvalidTextsException $refused) {
                throw $refused->inSection($place);
            }
        }

        return $sections;
    }

    /**
     * @return list<TextSection>
     */
    public function sectionsIn(Edition $edition): array
    {
        return array_values(array_filter($this->sections, static fn (TextSection $section): bool => $section->isIn($edition)));
    }

    /**
     * As they are to be stored over a revision
     */
    public function next(int $revision): self
    {
        return clone ($this, ['revision' => $revision + 1]);
    }

    public function isEmpty(): bool
    {
        return $this->introduction === null && $this->sections === [] && $this->signature->isEmpty();
    }
}
