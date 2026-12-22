<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Entities;

use DateTimeImmutable;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\ValueObjects\FiscalYear;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;

/**
 * The association's activity report of a fiscal year. It keeps nothing about anybody, not even
 * who created it.
 */
final class ActivityReport
{
    private function __construct(
        public readonly string $id,
        public private(set) FiscalYear $fiscalYear,
        public private(set) ReportPeriod $period,
        public readonly ReportStatus $status,
        public readonly ?DateTimeImmutable $generatedAt,
    ) {}

    public static function draft(string $id, FiscalYear $fiscalYear, ReportPeriod $period): self
    {
        return new self($id, $fiscalYear, $period, ReportStatus::Draft, null);
    }

    /**
     * A report as it was stored
     */
    public static function restore(string $id, FiscalYear $fiscalYear, ReportPeriod $period, ReportStatus $status, ?DateTimeImmutable $generatedAt): self
    {
        return new self($id, $fiscalYear, $period, $status, $generatedAt);
    }

    /**
     * @throws ReportLockedException unless it is a draft
     */
    public function change(FiscalYear $fiscalYear, ReportPeriod $period): void
    {
        if (! $this->status->isEditable()) {
            throw ReportLockedException::whileItIs($this->status);
        }

        $this->fiscalYear = $fiscalYear;
        $this->period = $period;
    }

    /**
     * @throws ReportLockedException while it is being generated
     */
    public function assertDeletable(): void
    {
        if (! $this->status->isDeletable()) {
            throw ReportLockedException::whileItIs($this->status);
        }
    }
}
