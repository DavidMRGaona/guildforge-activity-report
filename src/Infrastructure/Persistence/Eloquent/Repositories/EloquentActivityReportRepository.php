<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Domain\ValueObjects\FiscalYear;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

final readonly class EloquentActivityReportRepository implements ActivityReportRepositoryInterface
{
    public function find(string $id): ?ActivityReport
    {
        $model = ActivityReportModel::query()->find($id);

        return $model instanceof ActivityReportModel ? $this->toEntity($model) : null;
    }

    public function findForUpdate(string $id): ?ActivityReport
    {
        $model = ActivityReportModel::query()->lockForUpdate()->find($id);

        return $model instanceof ActivityReportModel ? $this->toEntity($model) : null;
    }

    public function findForReading(string $id): ?ActivityReport
    {
        $model = ActivityReportModel::query()->sharedLock()->find($id);

        return $model instanceof ActivityReportModel ? $this->toEntity($model) : null;
    }

    public function findOverlapping(ReportPeriod $period, ?string $exceptId = null): ?ActivityReport
    {
        // whereDate: SQLite keeps a day with a time after it, which sorts after the bare day
        $model = ActivityReportModel::query()
            ->whereDate('starts_on', '<=', $period->endsOn->format('Y-m-d'))
            ->whereDate('ends_on', '>=', $period->startsOn->format('Y-m-d'))
            ->when($exceptId !== null, static fn (Builder $query): Builder => $query->whereKeyNot($exceptId))
            ->orderBy('starts_on')
            ->first();

        return $model instanceof ActivityReportModel ? $this->toEntity($model) : null;
    }

    public function lastDay(): ?DateTimeImmutable
    {
        return ActivityReportModel::query()->orderByDesc('ends_on')->first()?->ends_on->toDateTimeImmutable();
    }

    public function add(ActivityReport $report): void
    {
        (new ActivityReportModel)->forceFill([
            'id' => $report->id,
            'status' => $report->status,
            'generated_at' => $report->generatedAt,
            ...$this->editable($report),
        ])->save();
    }

    public function save(ActivityReport $report): void
    {
        ActivityReportModel::query()->findOrFail($report->id)->fill($this->editable($report))->save();
    }

    public function saveStatus(ActivityReport $report): void
    {
        ActivityReportModel::query()->findOrFail($report->id)->forceFill([
            'status' => $report->status,
            'generated_at' => $report->generatedAt,
            'generation_id' => $report->generation?->id,
            'generation_requested_at' => $report->generation?->requestedAt,
            'generation_started_at' => $report->generation?->startedAt,
            'generation_problem' => $report->problem,
            'closed_at' => $report->closedAt,
        ])->save();
    }

    public function beingGenerated(): array
    {
        $ids = [];

        foreach (ActivityReportModel::query()->where('status', ReportStatus::Generating)->get(['id']) as $report) {
            $ids[] = $report->id;
        }

        return $ids;
    }

    public function delete(string $id): void
    {
        ActivityReportModel::query()->whereKey($id)->delete();
    }

    /**
     * @return array<string, string>
     */
    private function editable(ActivityReport $report): array
    {
        return [
            'fiscal_year' => $report->fiscalYear->value,
            'starts_on' => $report->period->startsOn->format('Y-m-d'),
            'ends_on' => $report->period->endsOn->format('Y-m-d'),
        ];
    }

    private function toEntity(ActivityReportModel $model): ActivityReport
    {
        return ActivityReport::restore(
            id: $model->id,
            fiscalYear: FiscalYear::of($model->fiscal_year),
            period: ReportPeriod::between($model->starts_on, $model->ends_on),
            status: $model->status,
            generatedAt: $model->generated_at?->toDateTimeImmutable(),
            generation: $model->generation(),
            problem: $model->generation_problem,
            closedAt: $model->closed_at?->toDateTimeImmutable(),
        );
    }
}
