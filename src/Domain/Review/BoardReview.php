<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

use Modules\ActivityReport\Domain\Draft\ReportActivity;

/**
 * Everything the board says of an activity: what it corrects, in which editions it goes, whether it is
 * hidden, and whether one the web no longer gives is kept. A generation reads it and never changes what the
 * board says.
 * `seen` is what the web said of each corrected field then, and `revision` tells one version from the next.
 */
final readonly class BoardReview
{
    /** The free texts among the corrected fields */
    private const array WRITTEN_ON_THE_WEB = [CorrectedField::Title->value => true, CorrectedField::Place->value => true];

    /**
     * @param  array<string, mixed>  $seen  by CorrectedField
     */
    public function __construct(
        public Corrections $corrections = new Corrections,
        public bool $isHidden = false,
        public bool $inExternal = true,
        public bool $inMembers = true,
        public bool $isKept = false,
        public array $seen = [],
        public Placement $placement = Placement::OnItsOwn,
        public int $revision = 0,
    ) {}

    /**
     * Written whole, with what the web says now in front
     */
    public function corrected(Corrections $corrections, bool $inExternal, bool $inMembers, ReportActivity $web): self
    {
        $seen = [];
        foreach ($corrections->fields() as $field) {
            $seen[$field->value] = $field->webValue($web);
        }

        return clone ($this->written($corrections, $inExternal, $inMembers), ['seen' => $seen]);
    }

    public function written(Corrections $corrections, bool $inExternal, bool $inMembers): self
    {
        return $this->next(['corrections' => $corrections, 'inExternal' => $inExternal, 'inMembers' => $inMembers]);
    }

    /**
     * The editions it was in stay, for when it is shown again
     */
    public function hidden(bool $isHidden): self
    {
        return $this->next(['isHidden' => $isHidden]);
    }

    public function kept(bool $isKept): self
    {
        return $this->next(['isKept' => $isKept]);
    }

    /**
     * Kept out of whatever its event was kept out of, once there is no event to ask
     */
    public function heldBackAs(self $event): self
    {
        return $this->next([
            'isHidden' => $this->isHidden || $event->isHidden,
            'inExternal' => $this->inExternal && $event->inExternal,
            'inMembers' => $this->inMembers && $event->inMembers,
        ]);
    }

    /**
     * Without the texts of the web, which are a copy of what it said when the board corrected them. No other version of it: the
     * board says the same.
     */
    public function forgettingWhatTheWebWrote(): self
    {
        return clone ($this, ['seen' => array_diff_key($this->seen, self::WRITTEN_ON_THE_WEB)]);
    }

    public function remembersWhatTheWebWrote(): bool
    {
        return array_intersect_key($this->seen, self::WRITTEN_ON_THE_WEB) !== [];
    }

    public function placed(Placement $placement): self
    {
        return clone ($this, ['placement' => $placement]);
    }

    public function isShownIn(Edition $edition): bool
    {
        return ! $this->isHidden && match ($edition) {
            Edition::External => $this->inExternal,
            Edition::Members => $this->inMembers,
        };
    }

    /**
     * Whether it keeps the activity out of any edition
     */
    public function holdsBack(): bool
    {
        return $this->isHidden || ! $this->inExternal || ! $this->inMembers;
    }

    /**
     * Whether something would be lost if the activity were no longer shown
     */
    public function hasInput(): bool
    {
        return $this->corrections->fields() !== [] || $this->corrections->description !== null || $this->holdsBack();
    }

    /**
     * The corrected fields the web says something else of now than when they were corrected. Of what is
     * forgotten nobody can tell.
     *
     * @return list<CorrectedField>
     */
    public function changedOnTheWeb(ReportActivity $activity): array
    {
        return array_values(array_filter($this->corrections->fields(), function (CorrectedField $field) use ($activity): bool {
            if (! array_key_exists($field->value, $this->seen)) {
                return false;
            }

            $now = $field->webValue($activity);
            $then = $this->seen[$field->value];

            // Only the total was corrected: how the web tells them apart is not over anything
            return is_array($now) && is_array($then) && $this->corrections->attendance?->hasSplit() === false
                ? $now[0] !== $then[0]
                : $now !== $then;
        }));
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function next(array $changes): self
    {
        return clone ($this, [...$changes, 'revision' => $this->revision + 1]);
    }
}
