<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Texts;

use DateTimeImmutable;
use Modules\ActivityReport\Domain\Exceptions\InvalidTextsException;
use Modules\ActivityReport\Domain\Text\PlainText;

/**
 * Who signs a report, by role only: the name is written by hand on the paper, over the space left for it,
 * and never kept. Optional, and so are the place and the day, which are nothing without a role that signs.
 */
final readonly class Signature
{
    public const int MAX_ROLES = 6;

    public const int MAX_ROLE = 100;

    public const int MAX_PLACE = 150;

    /** @var list<string> */
    public array $roles;

    public ?string $place;

    public ?DateTimeImmutable $day;

    /**
     * @param  list<string>  $roles  a blank one is none
     * @param  DateTimeImmutable|null  $day  a day of the calendar, without a time
     *
     * @throws InvalidTextsException
     */
    public function __construct(array $roles = [], ?string $place = null, ?DateTimeImmutable $day = null)
    {
        $this->roles = array_values(array_filter(array_map(PlainText::line(...), $roles), static fn (?string $role): bool => $role !== null));
        $this->place = $this->roles === [] ? null : PlainText::line($place);
        $this->day = $this->roles === [] ? null : $day;

        if (count($this->roles) > self::MAX_ROLES) {
            throw InvalidTextsException::because(TextProblem::TooMany, 'signature_roles');
        }

        if (array_any($this->roles, static fn (string $role): bool => mb_strlen($role) > self::MAX_ROLE)) {
            throw InvalidTextsException::because(TextProblem::TooLong, 'signature_roles');
        }

        if (mb_strlen((string) $this->place) > self::MAX_PLACE) {
            throw InvalidTextsException::because(TextProblem::TooLong, 'signature_place');
        }
    }

    public function isEmpty(): bool
    {
        return $this->roles === [];
    }
}
