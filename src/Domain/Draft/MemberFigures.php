<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Enums\MemberHistoryGap;

/**
 * The members of the association at the start and at the close of the period, and how many joined and
 * left. What is not known is null, never a 0, and `gap` or `unreadable` say why.
 */
final readonly class MemberFigures
{
    /**
     * @param  string|null  $closingDay  `Y-m-d`: the last day of the period, or the one it was generated on
     * @param  list<array{from: int, to: int|null, count: int}>|null  $byAge
     * @param  bool  $unreadable  it could not be read; any figure is the one of an earlier generation
     */
    public function __construct(
        public ?int $opening = null,
        public ?int $joined = null,
        public ?int $left = null,
        public ?int $closing = null,
        public ?string $closingDay = null,
        public ?array $byAge = null,
        public ?int $withoutAge = null,
        public ?AssociationMemberCountSource $source = null,
        public bool $approximate = false,
        public ?MemberHistoryGap $gap = null,
        public bool $unreadable = false,
    ) {}

    /**
     * The ones known before, if any, when they cannot be read now
     */
    public static function unreadable(?self $earlier): self
    {
        return $earlier instanceof self ? new self(
            $earlier->opening,
            $earlier->joined,
            $earlier->left,
            $earlier->closing,
            $earlier->closingDay,
            $earlier->byAge,
            $earlier->withoutAge,
            $earlier->source,
            $earlier->approximate,
            $earlier->gap,
            unreadable: true,
        ) : new self(unreadable: true);
    }
}
