<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Texts;

use Modules\ActivityReport\Domain\Exceptions\InvalidTextsException;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Text\PlainText;

/**
 * A section the board adds, with its title and its text, for one edition or for both
 */
final readonly class TextSection
{
    public const int MAX_TITLE = 150;

    public const int MAX_BODY = 10_000;

    public string $title;

    public string $body;

    /**
     * @throws InvalidTextsException
     */
    public function __construct(string $title, string $body, public bool $inExternal = true, public bool $inMembers = true)
    {
        $this->title = PlainText::line($title) ?? throw InvalidTextsException::because(TextProblem::Missing, 'title');
        $this->body = PlainText::paragraphs($body) ?? throw InvalidTextsException::because(TextProblem::Missing, 'body');

        foreach (['title' => self::MAX_TITLE, 'body' => self::MAX_BODY] as $field => $most) {
            if (mb_strlen($this->{$field}) > $most) {
                throw InvalidTextsException::because(TextProblem::TooLong, $field);
            }
        }

        if (! $inExternal && ! $inMembers) {
            throw InvalidTextsException::because(TextProblem::NoEdition, 'editions');
        }
    }

    public function isIn(Edition $edition): bool
    {
        return match ($edition) {
            Edition::External => $this->inExternal,
            Edition::Members => $this->inMembers,
        };
    }
}
