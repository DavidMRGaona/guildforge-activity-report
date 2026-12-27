<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\PeriodActivities\AttendanceBasis;
use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\AttendanceNotice;

/**
 * An activity of a report, with the figures of the web. Written only by the generation, except the ones
 * the board adds, which it never touches. What the board says of the ones of the web is its `review`.
 *
 * @property string $id
 * @property string $report_id
 * @property string $source
 * @property string $source_id
 * @property ActivityState $state
 * @property string|null $parent_id
 * @property PeriodActivityKind $kind
 * @property string $title
 * @property Carbon $starts_at
 * @property Carbon|null $ends_at
 * @property string|null $place
 * @property string|null $event_id
 * @property string|null $campaign_id
 * @property string|null $campaign_title
 * @property string|null $game_system_id
 * @property string|null $game_system_name
 * @property int|null $member_price_cents
 * @property int|null $non_member_price_cents
 * @property PeriodActivityAccess|null $access
 * @property AttendanceBasis $attendance_basis
 * @property AttendanceNotice|null $attendance_notice
 * @property int|null $attendees
 * @property int|null $attendees_members
 * @property int|null $attendees_non_members
 * @property int|null $attendees_no_data
 * @property int|null $attendees_guests
 * @property int|null $attendees_unidentified
 * @property int|null $attendees_least_people
 * @property list<string> $attendance_modules
 * @property int|null $volunteers
 * @property bool $volunteers_partial
 * @property int|null $volunteers_own
 * @property int $volunteers_guests
 * @property array<string, array<string, int>>|null $counted
 * @property bool $was_counted
 * @property bool $is_told_gone
 * @property bool $is_replaced
 * @property bool $has_escaped
 * @property-read ActivityReportActivityModel|null $parent
 * @property-read ActivityReportReviewModel|null $review
 * @property-read Collection<int, ActivityReportActivityModel> $within
 */
final class ActivityReportActivityModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'activity_report_activities';

    /**
     * @var list<string>
     */
    protected $guarded = ['*'];

    /**
     * The one it is shown within
     *
     * @return BelongsTo<self, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * The ones shown within it
     *
     * @return HasMany<self, $this>
     */
    public function within(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return HasOne<ActivityReportReviewModel, $this>
     */
    public function review(): HasOne
    {
        return $this->hasOne(ActivityReportReviewModel::class, 'activity_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => ActivityState::class,
            'kind' => PeriodActivityKind::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'member_price_cents' => 'integer',
            'non_member_price_cents' => 'integer',
            'access' => PeriodActivityAccess::class,
            'attendance_basis' => AttendanceBasis::class,
            'attendance_notice' => AttendanceNotice::class,
            'attendees' => 'integer',
            'attendees_members' => 'integer',
            'attendees_non_members' => 'integer',
            'attendees_no_data' => 'integer',
            'attendees_guests' => 'integer',
            'attendees_unidentified' => 'integer',
            'attendees_least_people' => 'integer',
            'attendance_modules' => 'array',
            'volunteers' => 'integer',
            'volunteers_partial' => 'boolean',
            'volunteers_own' => 'integer',
            'volunteers_guests' => 'integer',
            'counted' => 'array',
            'was_counted' => 'boolean',
            'is_told_gone' => 'boolean',
            'is_replaced' => 'boolean',
            'has_escaped' => 'boolean',
        ];
    }
}
