<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What a report says as a whole. A null figure is not known, never a 0.
 *
 * @property string $report_id
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property int $activities
 * @property int $upcoming
 * @property int $apart
 * @property int|null $attendances
 * @property int|null $attendances_members
 * @property int|null $attendances_non_members
 * @property int|null $attendances_no_data
 * @property int|null $attendances_guests
 * @property int $without_attendance
 * @property int|null $people
 * @property int|null $volunteers
 * @property int $volunteers_guests
 * @property int $without_volunteers
 * @property bool $is_partial
 * @property bool $is_mixed
 * @property bool $membership_unreadable
 * @property bool $membership_approximate
 * @property list<string> $membership_gaps
 * @property bool $members_unreadable
 * @property int|null $members_opening
 * @property int|null $members_joined
 * @property int|null $members_left
 * @property int|null $members_closing
 * @property Carbon|null $members_closing_day
 * @property list<array{from: int, to: int|null, count: int}>|null $members_by_age
 * @property int|null $members_without_age
 * @property AssociationMemberCountSource|null $members_source
 * @property bool $members_approximate
 * @property MemberHistoryGap|null $members_gap
 * @property list<array{type: string, label: string, outcome: string, read_at: string|null}> $sources
 * @property list<string> $unavailable_modules
 * @property bool $modules_unreadable
 * @property list<string> $inactive_modules
 * @property list<string> $uninstalled_modules
 */
final class ActivityReportDraftModel extends Model
{
    public $incrementing = false;

    protected $table = 'activity_report_drafts';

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
            'starts_on' => 'date:Y-m-d',
            'ends_on' => 'date:Y-m-d',
            'activities' => 'integer',
            'upcoming' => 'integer',
            'apart' => 'integer',
            'attendances' => 'integer',
            'attendances_members' => 'integer',
            'attendances_non_members' => 'integer',
            'attendances_no_data' => 'integer',
            'attendances_guests' => 'integer',
            'without_attendance' => 'integer',
            'people' => 'integer',
            'volunteers' => 'integer',
            'volunteers_guests' => 'integer',
            'without_volunteers' => 'integer',
            'is_partial' => 'boolean',
            'is_mixed' => 'boolean',
            'membership_unreadable' => 'boolean',
            'membership_approximate' => 'boolean',
            'membership_gaps' => 'array',
            'members_unreadable' => 'boolean',
            'members_opening' => 'integer',
            'members_joined' => 'integer',
            'members_left' => 'integer',
            'members_closing' => 'integer',
            'members_closing_day' => 'date:Y-m-d',
            'members_by_age' => 'array',
            'members_without_age' => 'integer',
            'members_source' => AssociationMemberCountSource::class,
            'members_approximate' => 'boolean',
            'members_gap' => MemberHistoryGap::class,
            'sources' => 'array',
            'unavailable_modules' => 'array',
            'modules_unreadable' => 'boolean',
            'inactive_modules' => 'array',
            'uninstalled_modules' => 'array',
        ];
    }
}
