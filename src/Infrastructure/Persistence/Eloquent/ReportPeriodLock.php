<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Persistence\Eloquent;

use Illuminate\Support\Facades\DB;

/**
 * One writer of periods at a time. No row of a report can be locked before the first one exists,
 * and no index both databases have can refuse an overlap, so whoever adds a report or changes its
 * period takes the only row of `activity_report_locks` first and looks for overlaps after. The
 * second one waits and then sees what the first stored.
 *
 * Taken before any other row, so two writers never wait for each other. Only PostgreSQL takes
 * these locks; SQLite writes one transaction at a time anyway.
 */
final readonly class ReportPeriodLock
{
    private const string TABLE = 'activity_report_locks';

    private const string PERIODS = 'periods';

    /**
     * Held until the surrounding transaction ends. The row is created by whoever needs it first;
     * a second one at once waits for it.
     */
    public function acquire(): void
    {
        DB::table(self::TABLE)->insertOrIgnore(['name' => self::PERIODS]);
        DB::table(self::TABLE)->where('name', self::PERIODS)->lockForUpdate()->value('name');
    }
}
