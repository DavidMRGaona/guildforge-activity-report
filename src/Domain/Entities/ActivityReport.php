<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Entities;

use DateTimeImmutable;
use Modules\ActivityReport\Domain\Enums\GenerationProblem;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Exceptions\ReportNotClosedException;
use Modules\ActivityReport\Domain\ValueObjects\FiscalYear;
use Modules\ActivityReport\Domain\ValueObjects\Generation;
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
        public private(set) ReportStatus $status,
        public private(set) ?DateTimeImmutable $generatedAt,
        public private(set) ?Generation $generation,
        public private(set) ?GenerationProblem $problem,
        public private(set) ?DateTimeImmutable $closedAt = null,
    ) {}

    public static function draft(string $id, FiscalYear $fiscalYear, ReportPeriod $period): self
    {
        return new self($id, $fiscalYear, $period, ReportStatus::Draft, null, null, null);
    }

    /**
     * A report as it was stored
     */
    public static function restore(string $id, FiscalYear $fiscalYear, ReportPeriod $period, ReportStatus $status, ?DateTimeImmutable $generatedAt, ?Generation $generation = null, ?GenerationProblem $problem = null, ?DateTimeImmutable $closedAt = null): self
    {
        return new self($id, $fiscalYear, $period, $status, $generatedAt, $generation, $problem, $closedAt);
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
     * What the board says of its activities and its own texts are written like the rest of it: a generation
     * under way has already read what is said of them, and a closed report is final
     *
     * @throws ReportLockedException unless it is a draft
     */
    public function assertReviewable(): void
    {
        if (! $this->status->isEditable()) {
            throw ReportLockedException::whileItIs($this->status);
        }
    }

    /**
     * Final until it is reopened. If its last generation went wrong, it is closed with what it had, and that
     * is still known once it is reopened.
     *
     * @throws ReportLockedException unless it is a draft
     */
    public function close(DateTimeImmutable $now): void
    {
        if (! $this->status->isEditable()) {
            throw ReportLockedException::whileItIs($this->status);
        }

        $this->status = ReportStatus::Closed;
        $this->closedAt = $now;
    }

    /**
     * @throws ReportNotClosedException
     */
    public function reopen(): void
    {
        if ($this->status !== ReportStatus::Closed) {
            throw ReportNotClosedException::withId($this->id);
        }

        $this->status = ReportStatus::Draft;
        $this->closedAt = null;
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

    /**
     * One that will never end gives way, so a report is never stuck when nobody sweeps the lost ones.
     *
     * @throws ReportLockedException unless it is a draft: also while it is already being generated
     */
    public function startGeneration(string $generationId, DateTimeImmutable $now): void
    {
        if ($this->status !== ReportStatus::Draft && ! $this->abandonedBecause($now) instanceof GenerationProblem) {
            throw ReportLockedException::whileItIs($this->status);
        }

        $this->status = ReportStatus::Generating;
        $this->generation = new Generation($generationId, $now);
        $this->problem = null;
    }

    public function isBeingGenerated(): bool
    {
        return $this->status === ReportStatus::Generating;
    }

    /**
     * Why the generation it waits for will never end; null while it still may, or when there is none
     */
    public function abandonedBecause(DateTimeImmutable $now): ?GenerationProblem
    {
        return $this->isBeingGenerated() ? Generation::problemOf($this->generation, $now) : null;
    }

    /**
     * Whether this is the generation it waits for: false once it ended, gave up or another began
     */
    public function isGeneratedBy(string $generationId): bool
    {
        return $this->isBeingGenerated() && $this->generation?->id === $generationId;
    }

    /**
     * A try begins, the first or another after one that failed
     */
    public function tryGeneration(DateTimeImmutable $now): void
    {
        $this->generation = $this->generation?->startedAt($now);
    }

    /**
     * Back to a draft, with what the web gave then
     */
    public function finishGeneration(DateTimeImmutable $generatedAt): void
    {
        $this->status = ReportStatus::Draft;
        $this->generatedAt = $generatedAt;
        $this->generation = null;
        $this->problem = null;
    }

    /**
     * Back to a draft, with what it had before
     */
    public function giveUpGeneration(GenerationProblem $problem): void
    {
        $this->status = ReportStatus::Draft;
        $this->generation = null;
        $this->problem = $problem;
    }
}
