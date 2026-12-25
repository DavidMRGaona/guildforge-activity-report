<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

use Modules\ActivityReport\Domain\Exceptions\InvalidCorrectionException;

/**
 * How many people attended according to the board, each once. Told apart in members, non-members and no
 * data only when the board writes the three, which then add up to the total. A 0 is a figure: not
 * writing anything is no correction at all.
 */
final readonly class AttendanceCorrection
{
    private function __construct(
        public int $total,
        public ?int $members,
        public ?int $nonMembers,
        public ?int $noData,
    ) {}

    /**
     * @throws InvalidCorrectionException
     */
    public static function of(int $total, ?int $members = null, ?int $nonMembers = null, ?int $noData = null): self
    {
        $split = [$members, $nonMembers, $noData];
        $written = array_filter($split, is_int(...));

        if (min([$total, ...$written]) < 0) {
            throw InvalidCorrectionException::because(CorrectionProblem::Negative);
        }

        if ($written !== [] && count($written) < 3) {
            throw InvalidCorrectionException::because(CorrectionProblem::IncompleteSplit);
        }

        if ($written !== [] && array_sum($written) !== $total) {
            throw InvalidCorrectionException::because(CorrectionProblem::SplitDoesNotAddUp);
        }

        return new self($total, $members, $nonMembers, $noData);
    }

    /**
     * As a form gives them, where any may be blank
     *
     * @throws InvalidCorrectionException
     */
    public static function written(?int $total, ?int $members, ?int $nonMembers, ?int $noData): ?self
    {
        if ($total !== null) {
            return self::of($total, $members, $nonMembers, $noData);
        }

        return [$members, $nonMembers, $noData] === [null, null, null]
            ? null
            : throw InvalidCorrectionException::because(CorrectionProblem::SplitWithoutTotal);
    }

    public function hasSplit(): bool
    {
        return $this->members !== null;
    }
}
