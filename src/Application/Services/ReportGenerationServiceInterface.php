<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Application\Services;

use Modules\ActivityReport\Domain\Enums\GenerationProblem;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\GenerationFailedException;
use Modules\ActivityReport\Domain\Exceptions\GenerationUnavailableException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;

/**
 * Fills a report with what the web knows, in the queue. Who may ask is decided by
 * ActivityReportPolicy. Each request has an id of its own, and only the job that carries the one the
 * report waits for writes on it.
 */
interface ReportGenerationServiceInterface
{
    /**
     * The report is being generated from now on, and the work goes to the queue. Of two people at
     * once, the second is refused.
     *
     * @throws ActivityReportNotFoundException
     * @throws ReportLockedException unless it is a draft
     * @throws GenerationUnavailableException while impersonating, or when it could not be queued
     */
    public function request(string $reportId): void;

    /**
     * Does the work. Nothing happens when the report no longer waits for this generation. Tried again
     * after a failure it starts over, and until the end the report keeps what it had.
     *
     * @throws GenerationFailedException
     */
    public function run(string $reportId, string $generationId): void;

    /**
     * The report goes back to a draft with what it had, and says why
     *
     * @return bool false when it no longer waited for this generation
     */
    public function giveUp(string $reportId, string $generationId, GenerationProblem $problem): bool;

    /**
     * Gives up the generations that will never end: their job was lost, or stopped without a word
     *
     * @return int how many
     */
    public function releaseAbandoned(): int;
}
