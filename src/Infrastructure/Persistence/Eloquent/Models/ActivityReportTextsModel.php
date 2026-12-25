<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What the board writes of its own in a report. Written only through ReportTextsServiceInterface.
 *
 * @property string $report_id
 * @property string|null $introduction
 * @property list<array{title: string, body: string, in_external: bool, in_members: bool}> $sections
 * @property list<string> $signature_roles
 * @property string|null $signature_place
 * @property Carbon|null $signature_day
 * @property int $revision
 */
final class ActivityReportTextsModel extends Model
{
    use StoresInstantsInStorageTimezone;

    public $incrementing = false;

    protected $table = 'activity_report_texts';

    protected $primaryKey = 'report_id';

    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sections' => 'array',
            'signature_roles' => 'array',
            'signature_day' => 'date:Y-m-d',
            'revision' => 'integer',
        ];
    }
}
