<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Application\DTOs;

use App\Domain\PeriodActivities\PeriodActivityKind;
use DateTimeImmutable;
use Modules\ActivityReport\Domain\Exceptions\InvalidCorrectionException;
use Modules\ActivityReport\Domain\Review\CorrectionProblem;

/**
 * An activity the board adds, whole. What it is not told is not known: the web says nothing of it.
 */
final readonly class ActivityByHandDTO
{
    /**
     * @param  ActivityReviewDTO  $values  the same fields as one of the web
     *
     * @throws InvalidCorrectionException
     */
    public function __construct(
        public PeriodActivityKind $kind,
        public DateTimeImmutable $startsAt,
        public ?DateTimeImmutable $endsAt,
        public ActivityReviewDTO $values,
    ) {
        if ($values->corrections->title === null) {
            throw InvalidCorrectionException::because(CorrectionProblem::WithoutTitle);
        }

        if ($endsAt instanceof DateTimeImmutable && $endsAt < $startsAt) {
            throw InvalidCorrectionException::because(CorrectionProblem::EndsBeforeItStarts);
        }
    }
}
