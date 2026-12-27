<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * An activity of the report with the figures of the web: as it was stored, or as it is to be. Within
 * another one (`parent`) it is shown there and adds nothing to the totals. `isReplaced` when the web gave it
 * as something else the last time that was known, and `hasEscaped` when the board had hidden it, or taken it
 * out of an edition, with the one it was within, and it came out of there since. `wasCounted` when it was
 * one of the report the last time it was generated, so the figures of its event were worked out with it. `isToldGone`
 * when the last generation was told that the web no longer gives it as this, and it is not that it was gone
 * already and nobody could tell: only then is anything of it erased, its place and later its row.
 */
final readonly class ReportActivity
{
    public function __construct(
        public ActivityFacts $facts,
        public ActivityState $state,
        public AttendanceFigures $attendance,
        public VolunteerFigures $volunteers,
        public ?ActivityKey $parent = null,
        public bool $isReplaced = false,
        public bool $hasEscaped = false,
        public bool $wasCounted = false,
        public bool $isToldGone = false,
    ) {}

    /**
     * Whether it adds to the totals
     */
    public function isCounted(): bool
    {
        return $this->state->counts() && ! $this->parent instanceof ActivityKey;
    }

    public function become(ActivityState $state): self
    {
        return clone ($this, ['state' => $state]);
    }

    public function withFacts(ActivityFacts $facts): self
    {
        return clone ($this, ['facts' => $facts]);
    }

    public function replaced(bool $isReplaced): self
    {
        return clone ($this, ['isReplaced' => $isReplaced]);
    }

    public function toldGone(bool $isToldGone): self
    {
        return clone ($this, ['isToldGone' => $isToldGone]);
    }

    public function counted(bool $wasCounted): self
    {
        return clone ($this, ['wasCounted' => $wasCounted]);
    }

    public function escaped(bool $hasEscaped): self
    {
        return clone ($this, ['hasEscaped' => $hasEscaped]);
    }
}
