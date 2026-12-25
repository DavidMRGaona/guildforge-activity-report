<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Services;

use Illuminate\Support\Facades\DB;
use Modules\ActivityReport\Application\Services\ReportTextsServiceInterface;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\TextsChangedException;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\TextsRepositoryInterface;
use Modules\ActivityReport\Domain\Texts\BoardTexts;

final readonly class ReportTextsService implements ReportTextsServiceInterface
{
    public function __construct(
        private ActivityReportRepositoryInterface $reports,
        private TextsRepositoryInterface $texts,
    ) {}

    public function of(string $reportId): BoardTexts
    {
        return $this->texts->of($reportId);
    }

    public function save(string $reportId, int $revision, BoardTexts $texts): void
    {
        DB::transaction(function () use ($reportId, $revision, $texts): void {
            $report = $this->reports->findForUpdate($reportId) ?? throw ActivityReportNotFoundException::withId($reportId);
            $report->assertReviewable();

            if ($this->texts->of($reportId)->revision !== $revision) {
                throw TextsChangedException::sinceTheyWereRead($reportId);
            }

            $this->texts->save($reportId, $texts->next($revision));
        });
    }
}
