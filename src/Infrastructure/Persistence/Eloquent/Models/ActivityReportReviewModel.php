<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Model;
use Modules\ActivityReport\Domain\Review\Placement;

/**
 * What the board says of an activity. Written only through ActivityReviewServiceInterface: a generation reads
 * it and only takes out of `seen` the texts of what the web no longer gives.
 *
 * @property string $activity_id
 * @property string|null $title
 * @property string|null $place
 * @property string|null $description
 * @property PeriodActivityAccess|null $access
 * @property int|null $member_price_cents
 * @property int|null $non_member_price_cents
 * @property int|null $attendees
 * @property int|null $attendees_members
 * @property int|null $attendees_non_members
 * @property int|null $attendees_no_data
 * @property int|null $volunteers
 * @property bool $is_hidden
 * @property bool $in_external
 * @property bool $in_members
 * @property bool $is_kept
 * @property array<string, mixed> $seen
 * @property Placement $placement
 * @property int $revision
 */
final class ActivityReportReviewModel extends Model
{
    use StoresInstantsInStorageTimezone;

    public $incrementing = false;

    protected $table = 'activity_report_reviews';

    protected $primaryKey = 'activity_id';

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
            'access' => PeriodActivityAccess::class,
            'member_price_cents' => 'integer',
            'non_member_price_cents' => 'integer',
            'attendees' => 'integer',
            'attendees_members' => 'integer',
            'attendees_non_members' => 'integer',
            'attendees_no_data' => 'integer',
            'volunteers' => 'integer',
            'is_hidden' => 'boolean',
            'in_external' => 'boolean',
            'in_members' => 'boolean',
            'is_kept' => 'boolean',
            'seen' => 'array',
            'placement' => Placement::class,
            'revision' => 'integer',
        ];
    }
}
