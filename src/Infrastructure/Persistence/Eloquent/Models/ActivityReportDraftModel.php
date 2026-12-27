<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\ActivityReport\Domain\Draft\InternalLife;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;

/**
 * What a report says as a whole. A null figure is not known, never a 0.
 *
 * @property string $report_id
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property int $upcoming
 * @property int|null $people_external
 * @property int|null $volunteers_external
 * @property bool $is_partial_external
 * @property bool $is_outdated_external
 * @property int|null $people_members
 * @property int|null $volunteers_members
 * @property bool $is_partial_members
 * @property bool $is_outdated_members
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
 * @property array{sources: list<array{type: string, label: string, is_read: bool, read_at: string|null, totals: list<array{key: string, label: string, count: int}>|null}>, unavailable_modules: list<string>, modules_unreadable: bool}|null $internal_life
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
     * The one it was generated for
     */
    public function period(): ReportPeriod
    {
        return ReportPeriod::between($this->starts_on, $this->ends_on);
    }

    /**
     * Null when it was generated before there was any
     */
    public function internalLife(): ?InternalLife
    {
        return $this->internal_life === null ? null : InternalLife::fromArray($this->internal_life);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'date:Y-m-d',
            'ends_on' => 'date:Y-m-d',
            'upcoming' => 'integer',
            'people_external' => 'integer',
            'volunteers_external' => 'integer',
            'is_partial_external' => 'boolean',
            'is_outdated_external' => 'boolean',
            'people_members' => 'integer',
            'volunteers_members' => 'integer',
            'is_partial_members' => 'boolean',
            'is_outdated_members' => 'boolean',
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
            'internal_life' => 'array',
        ];
    }
}
