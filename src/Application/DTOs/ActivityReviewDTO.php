<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Application\DTOs;

use Modules\ActivityReport\Domain\Exceptions\InvalidCorrectionException;
use Modules\ActivityReport\Domain\Review\CorrectionProblem;
use Modules\ActivityReport\Domain\Review\Corrections;

/**
 * What the board writes of an activity of the web, whole: what is not corrected goes back to the web
 */
final readonly class ActivityReviewDTO
{
    /**
     * @throws InvalidCorrectionException when it goes in no edition: that is hiding it
     */
    public function __construct(
        public Corrections $corrections,
        public bool $inExternal = true,
        public bool $inMembers = true,
    ) {
        if (! $inExternal && ! $inMembers) {
            throw InvalidCorrectionException::because(CorrectionProblem::NoEdition);
        }
    }
}
