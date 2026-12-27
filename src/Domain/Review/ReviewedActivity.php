<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

use App\Domain\PeriodActivities\PeriodActivityKind;
use Modules\ActivityReport\Domain\Draft\ActivityFacts;
use Modules\ActivityReport\Domain\Draft\ActivityKey;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\AttendanceFigures;
use Modules\ActivityReport\Domain\Draft\ReportActivity;
use Modules\ActivityReport\Domain\Draft\VolunteerFigures;

/**
 * An activity as it stands: what the web gives with what the board says over it. Made only by
 * ReviewedDraft, which has the others in front. `web` is still what the web says.
 */
final readonly class ReviewedActivity
{
    /**
     * @param  bool  $counts  whether it is one of the activities of the report
     * @param  ActivityKey|null  $parent  the one it is shown within
     * @param  list<Edition>  $editions  the ones it is shown in; one within another, only where that one is
     * @param  bool  $isHidden  by itself, with the one it is shown within or with its former event
     * @param  bool  $isReplaced  the web gives it now as something else
     * @param  ActivityKey|null  $formerEvent  its event, which no longer counts, when what the board said of it still
     *                                         keeps this one out of some edition
     */
    public function __construct(
        public ReportActivity $web,
        public BoardReview $review,
        public ActivityFacts $facts,
        public AttendanceFigures $attendance,
        public VolunteerFigures $volunteers,
        public bool $counts,
        public ?ActivityKey $parent,
        public array $editions,
        public bool $isHidden,
        public bool $isReplaced,
        public ?ActivityKey $formerEvent = null,
    ) {}

    public function isByHand(): bool
    {
        return $this->facts->key->isByHand();
    }

    public function isOnItsOwn(): bool
    {
        return $this->counts && ! $this->parent instanceof ActivityKey;
    }

    /**
     * An event that is one with its only tournament: of what the board writes of it, only the name, the editions
     * and the volunteers (a minimum of the tournament) are used
     */
    public function isToldAsItsTournament(): bool
    {
        return $this->parent instanceof ActivityKey && $this->facts->kind === PeriodActivityKind::Event;
    }

    public function isShownIn(Edition $edition): bool
    {
        return in_array($edition, $this->editions, true);
    }

    public function placement(): Placement
    {
        return match (true) {
            ! $this->counts => Placement::Apart,
            $this->parent instanceof ActivityKey => Placement::Within,
            default => Placement::OnItsOwn,
        };
    }

    /**
     * Whether the board may ask for it to count although the web no longer gives it. One that the web
     * gives as something else would count twice.
     */
    public function canBeKept(): bool
    {
        return $this->web->state === ActivityState::Gone && ! $this->isReplaced;
    }

    public function isKept(): bool
    {
        return $this->review->isKept && $this->canBeKept();
    }

    /**
     * Whether closing the report deletes it: the last generation was told that it is gone, and the board does
     * not keep it or another row tells the same thing. The place is forgotten by the same rule.
     */
    public function goesOnClosing(): bool
    {
        return $this->web->isToldGone && ! $this->counts;
    }

    /**
     * Whether what the board said of it is no longer over anything it can see: the activity went away, or
     * is now shown within another. Its figures would not mean the same there, so nothing is moved.
     */
    public function hasUnusedInput(): bool
    {
        if ($this->isByHand() || ! $this->review->hasInput() || $this->review->placement === Placement::Apart) {
            return false;
        }

        if (! $this->counts) {
            // Hidden and gone is what was asked for, unless it is back as something else
            return $this->web->state === ActivityState::Gone && ($this->isReplaced || $this->review->corrections->fields() !== [] || $this->review->corrections->description !== null);
        }

        return $this->review->placement === Placement::OnItsOwn && $this->parent instanceof ActivityKey;
    }
}
