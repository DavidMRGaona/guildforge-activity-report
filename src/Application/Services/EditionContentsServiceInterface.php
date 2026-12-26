<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Application\Services;

use Modules\ActivityReport\Domain\Editions\EditionContents;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\ReportNotReadyException;
use Modules\ActivityReport\Domain\Review\Edition;

/**
 * An edition of a report to be printed or downloaded, in any status. It only reads. Who may have it is
 * decided by ActivityReportPolicy.
 */
interface EditionContentsServiceInterface
{
    /**
     * All of one moment: never half of what somebody was writing
     *
     * @throws ActivityReportNotFoundException
     * @throws ReportNotReadyException when it was never generated, or its period has changed since
     */
    public function of(string $reportId, Edition $edition): EditionContents;
}
