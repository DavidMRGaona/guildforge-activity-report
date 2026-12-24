<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Services;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\ActivityReport\Application\Services\DraftGeneratorInterface;
use Modules\ActivityReport\Application\Services\ReportGenerationServiceInterface;
use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\Enums\GenerationProblem;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\GenerationFailedException;
use Modules\ActivityReport\Domain\Exceptions\GenerationUnavailableException;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\DraftRepositoryInterface;
use Modules\ActivityReport\Domain\ValueObjects\Generation;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use Modules\ActivityReport\Infrastructure\Jobs\GenerateReportJob;
use Throwable;

/**
 * Every change of a generation holds the row of the report and looks again at which generation it
 * waits for. The web is asked in between, outside any transaction. Logs carry ids of reports only.
 */
final readonly class ReportGenerationService implements ReportGenerationServiceInterface
{
    public function __construct(
        private ActivityReportRepositoryInterface $reports,
        private DraftRepositoryInterface $drafts,
        private DraftGeneratorInterface $generator,
        private ImpersonationContextInterface $impersonation,
        private Dispatcher $bus,
    ) {}

    public function request(string $reportId): void
    {
        if ($this->impersonation->isActive()) {
            throw GenerationUnavailableException::whileImpersonating();
        }

        $generationId = Str::uuid7()->toString();

        DB::transaction(function () use ($reportId, $generationId): void {
            $report = $this->reports->findForUpdate($reportId) ?? throw ActivityReportNotFoundException::withId($reportId);
            $report->startGeneration($generationId, $this->now());
            $this->reports->saveGeneration($report);
        });

        try {
            $this->bus->dispatch(new GenerateReportJob($reportId, $generationId)->afterCommit());
        } catch (Throwable $exception) {
            // A queue that runs jobs at once gets here too when the job fails, and it has given up by then
            if ($this->giveUp($reportId, $generationId, GenerationProblem::NeverStarted)) {
                Log::error('The generation of an activity report could not be queued.', ['report_id' => $reportId, 'exception' => $exception::class]);

                throw GenerationUnavailableException::notQueued();
            }
        }
    }

    public function run(string $reportId, string $generationId): void
    {
        try {
            $period = $this->begin($reportId, $generationId);

            if (! $period instanceof ReportPeriod) {
                return;
            }

            $generated = $this->generator->generate($period, $this->drafts->earlier($reportId), $this->now());

            $this->whileItWaitsFor($reportId, $generationId, function (ActivityReport $report) use ($period, $generated): void {
                if (! $report->period->equals($period)) {
                    throw GenerationFailedException::periodChanged();
                }

                $this->drafts->store($report->id, $generated);
                $report->finishGeneration($generated->generatedAt);
            });
        } catch (Throwable $exception) {
            throw GenerationFailedException::because($exception);
        }
    }

    public function giveUp(string $reportId, string $generationId, GenerationProblem $problem): bool
    {
        return $this->whileItWaitsFor($reportId, $generationId, static function (ActivityReport $report) use ($problem): void {
            $report->giveUpGeneration($problem);
        });
    }

    public function releaseAbandoned(): int
    {
        $released = 0;

        foreach ($this->reports->beingGenerated() as $reportId) {
            $released += DB::transaction(function () use ($reportId): int {
                $report = $this->reports->findForUpdate($reportId);

                if (! $report instanceof ActivityReport || ! $report->isBeingGenerated()) {
                    return 0;
                }

                $problem = $report->generation instanceof Generation ? $report->generation->problemAt($this->now()) : GenerationProblem::NeverStarted;

                if (! $problem instanceof GenerationProblem) {
                    return 0;
                }

                $report->giveUpGeneration($problem);
                $this->reports->saveGeneration($report);
                Log::warning('The generation of an activity report was abandoned.', ['report_id' => $reportId, 'problem' => $problem->value]);

                return 1;
            });
        }

        return $released;
    }

    /**
     * Notes that a try begins; the period to ask for, or null when nobody waits for it any more
     */
    private function begin(string $reportId, string $generationId): ?ReportPeriod
    {
        $period = null;

        $this->whileItWaitsFor($reportId, $generationId, function (ActivityReport $report) use (&$period): void {
            $report->tryGeneration($this->now());
            $period = $report->period;
        });

        return $period;
    }

    /**
     * Changes the report with its row held, unless it closed, was deleted, or waits for another
     * generation or none
     *
     * @param  Closure(ActivityReport): void  $change
     */
    private function whileItWaitsFor(string $reportId, string $generationId, Closure $change): bool
    {
        return DB::transaction(function () use ($reportId, $generationId, $change): bool {
            $report = $this->reports->findForUpdate($reportId);

            if (! $report instanceof ActivityReport || ! $report->isGeneratedBy($generationId)) {
                return false;
            }

            $change($report);
            $this->reports->saveGeneration($report);

            return true;
        });
    }

    private function now(): DateTimeImmutable
    {
        return Carbon::now()->toDateTimeImmutable();
    }
}
