<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\Contribution;
use Modules\ActivityReport\Domain\Review\DistinctFigures;

/**
 * What a generation leaves in the report: the figures of the web, and the ones that only it can work
 * out. The totals are not here: they are added up from the activities whenever they are read, with what
 * the board says (ReviewedDraft). Figures only, nobody's id.
 */
final readonly class Draft
{
    /**
     * @param  list<ReportActivity>  $activities  every one the report ever had and the new ones
     * @param  list<CampaignFigures>  $campaigns  of each edition
     * @param  array<string, DistinctFigures>  $distinct  by edition
     * @param  array<string, array<string, Contribution>>  $counted  what each activity added to them, by key and edition
     * @param  int  $upcoming  how many activities of the period are still to come
     * @param  array<string, BoardReview>  $forgotten  by key, what the board says of the ones whose place is forgotten, once what the web said is out of it
     */
    public function __construct(
        public array $activities,
        public array $campaigns,
        public array $distinct,
        public array $counted,
        public int $upcoming,
        public array $forgotten = [],
    ) {}
}
