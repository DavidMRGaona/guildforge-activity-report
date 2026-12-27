<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Modules\ActivityReport\Application\Services\ReportGenerationServiceInterface;
use Modules\ActivityReport\Domain\Enums\GenerationProblem;
use Modules\ActivityReport\Domain\Exceptions\GenerationFailedException;
use Throwable;

/**
 * Generates a report. It carries the ids of the report and of its generation and nothing else: whoever
 * took part in what is asked again when it runs. Repeated, late or taken by two workers at once it is
 * harmless, since only the generation the report waits for is ever written, and once.
 */
final class GenerateReportJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** Under the queue's `retry_after`, so no second worker takes it while the first is still at it */
    public int $timeout = 600;

    /** It would take too long again: told at once */
    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $reportId,
        public readonly string $generationId,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(ReportGenerationServiceInterface $generations): void
    {
        try {
            $generations->run($this->reportId, $this->generationId);
        } catch (GenerationFailedException $failure) {
            // Whatever else fails may be over by the next try; settings stay as somebody left them
            $failure->problem === GenerationProblem::Settings ? $this->fail($failure) : throw $failure;
        }
    }

    public function failed(?Throwable $exception): void
    {
        $problem = $exception instanceof GenerationFailedException ? $exception->problem : GenerationProblem::Failed;

        if (! resolve(ReportGenerationServiceInterface::class)->giveUp($this->reportId, $this->generationId, $problem)) {
            return;
        }

        Log::error('An activity report could not be generated.', [
            'report_id' => $this->reportId,
            // Its own exception says only the class and the place of what failed
            'reason' => $exception instanceof GenerationFailedException ? $exception->getMessage() : ($exception instanceof Throwable ? $exception::class : null),
        ]);
    }
}
