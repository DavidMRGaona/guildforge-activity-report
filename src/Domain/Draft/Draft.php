<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * What the report is to hold: figures only, nobody's id
 */
final readonly class Draft
{
    /**
     * @param  list<ReportActivity>  $activities  every one the report ever had and the new ones
     * @param  list<CampaignFigures>  $campaigns
     */
    public function __construct(
        public array $activities,
        public array $campaigns,
        public DraftTotals $totals,
    ) {}
}
