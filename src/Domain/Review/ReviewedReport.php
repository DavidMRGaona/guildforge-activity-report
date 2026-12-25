<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

use DateTimeImmutable;
use Modules\ActivityReport\Domain\Draft\CampaignFigures;

/**
 * A report as it stands: its activities with what the board says, and what the last generation left of
 * each edition. What the panel shows and what the editions are made of.
 */
final readonly class ReviewedReport
{
    /**
     * @param  array<string, string>  $keys  the key of each activity by the id of its row
     * @param  array<string, DistinctFigures>  $distinct  by edition
     * @param  list<CampaignFigures>  $campaigns  of each edition
     */
    public function __construct(
        public ReviewedDraft $draft,
        private array $keys = [],
        private array $distinct = [],
        private array $campaigns = [],
        private ?DateTimeImmutable $generatedAt = null,
    ) {}

    /**
     * Which version of the activity this is, read with it: another once anybody writes about it, or once the
     * report is generated again, when what the web says may be another thing than what was corrected. Null
     * when it is not in the report.
     */
    public function version(string $id): ?string
    {
        $activity = $this->activity($id);

        return $activity instanceof ReviewedActivity ? $activity->review->revision.' '.$this->generatedAt?->getTimestamp() : null;
    }

    /**
     * By the id of its row; null when it is not in the report
     */
    public function activity(string $id): ?ReviewedActivity
    {
        return $this->draft->activities[$this->keys[$id] ?? ''] ?? null;
    }

    /**
     * The ids of the rows of the activities that pass
     *
     * @param  callable(ReviewedActivity): bool  $passes
     * @return list<string>
     */
    public function idsWhere(callable $passes): array
    {
        return array_keys(array_filter($this->keys, fn (string $key): bool => $passes($this->draft->activities[$key])));
    }

    public function totals(Edition $edition): EditionTotals
    {
        return $this->draft->totals($edition, $this->distinct[$edition->value] ?? new DistinctFigures);
    }

    /**
     * @return list<CampaignFigures>
     */
    public function campaigns(Edition $edition): array
    {
        return $this->draft->campaigns($edition, $this->campaigns);
    }
}
