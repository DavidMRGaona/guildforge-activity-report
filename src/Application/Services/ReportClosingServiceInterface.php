<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Application\Services;

use Modules\ActivityReport\Domain\Closing\ClosingProspect;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\ReportChangedException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Exceptions\ReportNotClosedException;
use Modules\ActivityReport\Domain\Exceptions\ReportNotReadyException;

/**
 * Closing a report, which then changes in nothing, and reopening it
 */
interface ReportClosingServiceInterface
{
    /**
     * What closing it now would freeze, and why it cannot be closed if that is so
     *
     * @throws ActivityReportNotFoundException
     */
    public function prospect(string $reportId): ClosingProspect;

    /**
     * Deletes for good what the last generation was told that is gone and the board does not keep, which adds
     * nothing to the report (`ClosingProspect::going()`), and the texts of the web kept next to a correction
     *
     * @param  string  $version  of the prospect whoever closes it had in front
     *
     * @throws ActivityReportNotFoundException
     * @throws ReportLockedException unless it is a draft
     * @throws ReportChangedException when it is not that any more
     * @throws ReportNotReadyException until it is generated with everything the board changed
     */
    public function close(string $reportId, string $version): void;

    /**
     * A draft again, as it was closed
     *
     * @throws ActivityReportNotFoundException
     * @throws ReportNotClosedException
     */
    public function reopen(string $reportId): void;
}
