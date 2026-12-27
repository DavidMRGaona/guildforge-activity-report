<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Closing;

use DateTimeImmutable;
use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Domain\Review\ReviewedReport;
use Modules\ActivityReport\Domain\Texts\BoardTexts;

/**
 * What closing a report would freeze, all of one reading: `version` tells it from what it says after anybody
 * changes something, so what is closed is what was looked at.
 */
final readonly class ClosingProspect
{
    private function __construct(
        public string $version,
        public ?ClosingBlocker $blocker,
        public ReviewedReport $reviewed,
        public ?DateTimeImmutable $generatedAt,
        public bool $isOver,
    ) {}

    /**
     * The activities closing it deletes for good
     *
     * @return list<ReviewedActivity>
     */
    public function going(): array
    {
        return array_values(array_filter($this->reviewed->draft->activities, static fn (ReviewedActivity $activity): bool => $activity->goesOnClosing()));
    }

    /**
     * @param  DateTimeImmutable  $end  the first instant after the period, where people see it
     */
    public static function of(ActivityReport $report, BoardTexts $texts, ReviewedReport $reviewed, DateTimeImmutable $end, DateTimeImmutable $now): self
    {
        $isOver = $now >= $end;

        return new self(
            hash('sha256', implode("\n", [
                // Its period too can be edited, and until it is generated again that is a blocker
                $report->fiscalYear->value,
                $texts->revision,
                $reviewed->fingerprint(),
            ])),
            ClosingBlocker::ofPeriods($reviewed->period, $report->period) ?? match (true) {
                $isOver && $reviewed->generatedAt < $end => ClosingBlocker::GeneratedBeforeTheEnd,
                array_any(Edition::cases(), static fn (Edition $edition): bool => $reviewed->totals($edition)->outdated) => ClosingBlocker::Outdated,
                default => null,
            },
            $reviewed,
            $reviewed->generatedAt,
            $isOver,
        );
    }
}
