<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Modules\ActivityReport\Domain\Review\Edition;

/**
 * A campaign with sessions in a report. Worked out from them, so it is written again each time.
 *
 * @property string $id
 * @property string $report_id
 * @property Edition $edition
 * @property string $source
 * @property string $campaign_id
 * @property string $title
 * @property int $sessions
 * @property int $sessions_in_events
 * @property int|null $players
 * @property int|null $players_members
 * @property int|null $players_non_members
 * @property int|null $players_no_data
 * @property int|null $players_guest_attendances
 * @property int|null $players_unidentified_attendances
 * @property bool $players_partial
 */
final class ActivityReportCampaignModel extends Model
{
    use HasUuids;

    protected $table = 'activity_report_campaigns';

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
            'edition' => Edition::class,
            'sessions' => 'integer',
            'sessions_in_events' => 'integer',
            'players' => 'integer',
            'players_members' => 'integer',
            'players_non_members' => 'integer',
            'players_no_data' => 'integer',
            'players_guest_attendances' => 'integer',
            'players_unidentified_attendances' => 'integer',
            'players_partial' => 'boolean',
        ];
    }
}
