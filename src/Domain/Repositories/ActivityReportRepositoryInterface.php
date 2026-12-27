<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Repositories;

use DateTimeImmutable;
use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;

interface ActivityReportRepositoryInterface
{
    /**
     * Only to look at it: whoever writes holds its row
     */
    public function find(string $id): ?ActivityReport;

    /**
     * The report with its row locked until the surrounding transaction ends
     */
    public function findForUpdate(string $id): ?ActivityReport;

    /**
     * The report, with nobody able to write anything of it until the surrounding transaction ends. Others may
     * read it so at the same time.
     */
    public function findForReading(string $id): ?ActivityReport;

    /**
     * The earliest report sharing a day with the period, leaving one out (the one being edited)
     */
    public function findOverlapping(ReportPeriod $period, ?string $exceptId = null): ?ActivityReport;

    /**
     * The last day any report covers; null without reports
     */
    public function lastDay(): ?DateTimeImmutable;

    public function add(ActivityReport $report): void;

    /**
     * Its fiscal year and period, the only things that are edited
     */
    public function save(ActivityReport $report): void;

    /**
     * Its status, since when it is closed and what is known of its generation, never what is edited
     */
    public function saveStatus(ActivityReport $report): void;

    /**
     * The reports that are being generated, whoever does it
     *
     * @return list<string> their ids
     */
    public function beingGenerated(): array;

    public function delete(string $id): void;
}
