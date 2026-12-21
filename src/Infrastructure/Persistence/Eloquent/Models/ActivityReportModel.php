<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\ActivityReport\Domain\Enums\ReportStatus;

/**
 * A report as stored. Written only through ActivityReportServiceInterface; the panel reads it.
 *
 * @property string $id
 * @property string $fiscal_year
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property ReportStatus $status
 * @property Carbon|null $generated_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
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
        ];
    }
}
