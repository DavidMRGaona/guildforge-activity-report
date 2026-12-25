<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use App\Domain\PeriodActivities\AttendanceBasis;

/**
 * An activity as the web gives it now, with its people. `day` is the one it starts on as people read
 * it (`Y-m-d` in the display zone), which is the one members are told from the rest on.
 */
final readonly class ReadActivity
{
    /**
     * @param  People|null  $attendees  null when it is not known who attended, and `$unknownBecause` says why
     * @param  People|null  $volunteers  null when it is not known who ran it
     */
    private function __construct(
        public ActivityFacts $facts,
        public string $day,
        public AttendanceBasis $basis,
        public ?People $attendees,
        public ?AttendanceNotice $unknownBecause,
        public ?People $volunteers,
    ) {}

    public static function attendedBy(ActivityFacts $facts, string $day, AttendanceBasis $basis, People $attendees, ?People $volunteers): self
    {
        return new self($facts, $day, $basis, $attendees, null, $volunteers);
    }

    public static function withoutAttendance(ActivityFacts $facts, string $day, AttendanceNotice $because, ?People $volunteers): self
    {
        return new self($facts, $day, AttendanceBasis::Unknown, null, $because, $volunteers);
    }

    public function withFacts(ActivityFacts $facts): self
    {
        return clone ($this, ['facts' => $facts]);
    }
}
