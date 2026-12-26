<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Modules\ActivityReport\Domain\Closing\ClosingBlocker;
use Modules\ActivityReport\Domain\Enums\GenerationProblem;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\ValueObjects\Generation;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;

/**
 * A report as stored. Written only through ActivityReportServiceInterface; the panel reads it.
 *
 * @property string $id
 * @property string $fiscal_year
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property ReportStatus $status
 * @property Carbon|null $generated_at
 * @property string|null $generation_id
 * @property Carbon|null $generation_requested_at
 * @property Carbon|null $generation_started_at
 * @property GenerationProblem|null $generation_problem
 * @property Carbon|null $closed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ActivityReportDraftModel|null $draft
 * @property-read Collection<int, ActivityReportActivityModel> $activities
 * @property-read Collection<int, ActivityReportCampaignModel> $campaigns
 */
final class ActivityReportModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'activity_report_reports';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'fiscal_year',
        'starts_on',
        'ends_on',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            // Calendar days, also when serialized for the form: a bare `date` goes through UTC there
            'starts_on' => 'date:Y-m-d',
            'ends_on' => 'date:Y-m-d',
            'status' => ReportStatus::class,
            'generated_at' => 'datetime',
            'generation_requested_at' => 'datetime',
            'generation_started_at' => 'datetime',
            'generation_problem' => GenerationProblem::class,
            'closed_at' => 'datetime',
        ];
    }

    /**
     * The generation it waits for, if any
     */
    public function generation(): ?Generation
    {
        return $this->generation_id === null ? null : new Generation(
            $this->generation_id,
            ($this->generation_requested_at ?? $this->updated_at ?? Carbon::now())->toDateTimeImmutable(),
            $this->generation_started_at?->toDateTimeImmutable(),
        );
    }

    /**
     * Whether it is being generated and that may still end
     */
    public function isBeingGenerated(): bool
    {
        return $this->status === ReportStatus::Generating && ! $this->problem() instanceof GenerationProblem;
    }

    /**
     * Why the last generation gave up, or why the one it waits for will never end though nobody has said
     * so yet
     */
    public function problem(): ?GenerationProblem
    {
        return $this->status === ReportStatus::Generating
            ? Generation::problemOf($this->generation(), Carbon::now()->toDateTimeImmutable())
            : $this->generation_problem;
    }

    /**
     * Why what it says is not of the period it has now, or null when it is
     */
    public function periodBlocker(): ?ClosingBlocker
    {
        return ClosingBlocker::ofPeriods($this->draft?->period(), ReportPeriod::between($this->starts_on, $this->ends_on));
    }

    /**
     * What it says as a whole; none until it is generated for the first time
     *
     * @return HasOne<ActivityReportDraftModel, $this>
     */
    public function draft(): HasOne
    {
        return $this->hasOne(ActivityReportDraftModel::class, 'report_id');
    }

    /**
     * @return HasMany<ActivityReportActivityModel, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(ActivityReportActivityModel::class, 'report_id');
    }

    /**
     * @return HasMany<ActivityReportCampaignModel, $this>
     */
    public function campaigns(): HasMany
    {
        return $this->hasMany(ActivityReportCampaignModel::class, 'report_id');
    }
}
