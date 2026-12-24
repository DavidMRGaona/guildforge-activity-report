<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

/**
 * An activity of the report with the figures of the web: as it was stored, or as it is to be. Within
 * another one (`parent`) it is shown there and adds nothing to the totals.
 */
final readonly class ReportActivity
{
    public function __construct(
        public ActivityFacts $facts,
        public ActivityState $state,
        public AttendanceFigures $attendance,
        public VolunteerFigures $volunteers,
        public ?ActivityKey $parent = null,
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
        return new self($this->facts, $state, $this->attendance, $this->volunteers, $this->parent);
    }

    public function withFacts(ActivityFacts $facts): self
    {
        return new self($facts, $this->state, $this->attendance, $this->volunteers, $this->parent);
    }
}
