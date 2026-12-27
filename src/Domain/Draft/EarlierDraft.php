<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\Contribution;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;

/**
 * What a report already had, for the next generation to start from
 */
final readonly class EarlierDraft
{
    /**
     * @param  list<ReportActivity>  $activities
     * @param  list<CampaignFigures>  $campaigns
     * @param  list<SourceAnswer>  $sources
     * @param  array<string, BoardReview>  $reviews  what the board says, by key
     * @param  array<string, array<string, Contribution>>  $counted  what each activity added the last time, by key and edition
     * @param  ReportPeriod|null  $period  the one it was generated for; null when it never was
     */
    public function __construct(
        public array $activities = [],
        public array $campaigns = [],
        public array $sources = [],
        public ?MemberFigures $members = null,
        public ?ReportPeriod $period = null,
        public array $reviews = [],
        public array $counted = [],
        public ?InternalLife $internalLife = null,
    ) {}
}
