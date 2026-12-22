<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Application\DTOs;

/**
 * What a person writes about a report; the days as `Y-m-d`
 */
final readonly class ActivityReportDataDTO
{
    public function __construct(
        public string $fiscalYear,
        public string $startsOn,
        public string $endsOn,
    ) {}
}
