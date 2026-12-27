<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

use DateTimeImmutable;
use Modules\ActivityReport\Domain\Draft\CampaignFigures;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;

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
     * @param  ReportPeriod|null  $period  the one it was generated for; null when it never was
     */
    public function __construct(
        public ReviewedDraft $draft,
        private array $keys = [],
        private array $distinct = [],
        private array $campaigns = [],
        public ?DateTimeImmutable $generatedAt = null,
        public ?ReportPeriod $period = null,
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
     * What tells it from what it says once anybody writes about any activity, adds or deletes one, or
     * generates it again
     */
    public function fingerprint(): string
    {
        $versions = [];
        foreach (array_keys($this->keys) as $id) {
            $versions[] = $id.' '.$this->version($id);
        }

        sort($versions);

        return hash('sha256', implode("\n", [$this->generatedAt?->getTimestamp(), ...$versions]));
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

    /**
     * What the ones that stay inherit from the ones closing the report deletes (ReviewedDraft::inherited)
     *
     * @return array<string, BoardReview> by the id of the row
     */
    public function inherited(): array
    {
        $inherited = $this->draft->inherited();
        $reviews = [];
        foreach ($this->keys as $id => $key) {
            if (isset($inherited[$key])) {
                $reviews[$id] = $inherited[$key];
            }
        }

        return $reviews;
    }

    /**
     * Whether it has to be generated again because of what the board changed since: something its figures
     * need, or an activity it stopped keeping, which the event it was part of still counted then
     */
    public function isOutdated(): bool
    {
        return array_any(Edition::cases(), fn (Edition $edition): bool => $this->totals($edition)->outdated)
            || array_any($this->draft->activities, static fn (ReviewedActivity $activity): bool => $activity->goesOnClosing() && $activity->web->wasCounted);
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
