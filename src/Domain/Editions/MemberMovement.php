<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Editions;

use App\Domain\Authorization\Enums\MemberHistoryGap;
use Modules\ActivityReport\Domain\Draft\MemberFigures;

/**
 * How many members the association had at the start and how many joined and left, which only the members
 * are told: MembersAtClosing has the close, that both editions say. What is not known is null, never a 0,
 * with why when anybody knows it.
 */
final readonly class MemberMovement
{
    private function __construct(
        public ?int $opening,
        public ?int $joined,
        public ?int $left,
        public ?MemberHistoryGap $gap,
        public bool $isUnreadable,
    ) {}

    /**
     * That the figures are of an earlier reading is not said. With none kept, that it could not be read
     * now says more than why it was not known before.
     */
    public static function of(MemberFigures $members): self
    {
        $isUnreadable = $members->unreadable && $members->closing === null;

        return new self($members->opening, $members->joined, $members->left, $isUnreadable ? null : $members->gap, $isUnreadable);
    }
}
