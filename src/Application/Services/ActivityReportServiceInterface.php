<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Application\Services;

use Modules\ActivityReport\Application\DTOs\ActivityReportDataDTO;
use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\InvalidFiscalYearException;
use Modules\ActivityReport\Domain\Exceptions\InvalidReportPeriodException;
use Modules\ActivityReport\Domain\Exceptions\PeriodOverlapsException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Exceptions\UnusableSettingsException;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;

/**
 * The only way reports are written. Who may do it is decided by ActivityReportPolicy; what a
 * report allows, whoever asks, is decided here.
 */
interface ActivityReportServiceInterface
{
    /**
     * The period offered for a new report: the last fiscal year that is over, or the one under way when
     * another report has any of its days or the website had nothing in it. When the one under way is taken,
     * the first one after every report, which may not have started yet, even if the one that is over is
     * free and only had nothing in it. «Today» is the one of the display zone.
     */
    public function proposedPeriod(): ReportPeriod;

    /**
     * The report that shares a day with the period, if any; only to warn before saving
     */
    public function overlapping(ReportPeriod $period, ?string $exceptId = null): ?ActivityReport;

    /**
     * With the introduction of the settings, which is its own from then on
     *
     * @throws InvalidFiscalYearException
     * @throws InvalidReportPeriodException
     * @throws PeriodOverlapsException also when the other was added meanwhile
     * @throws UnusableSettingsException
     */
    public function create(ActivityReportDataDTO $data): ActivityReport;

    /**
     * @throws ActivityReportNotFoundException
     * @throws InvalidFiscalYearException
     * @throws InvalidReportPeriodException
     * @throws PeriodOverlapsException also when the other was added meanwhile
     * @throws ReportLockedException unless it is a draft
     */
    public function update(string $id, ActivityReportDataDTO $data): ActivityReport;

    /**
     * @throws ActivityReportNotFoundException
     * @throws ReportLockedException while it is being generated
     */
    public function delete(string $id): void;
}
