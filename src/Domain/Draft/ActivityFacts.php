<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use DateTimeImmutable;
use Modules\ActivityReport\Domain\Review\Corrections;

/**
 * What the web says of an activity, apart from its figures. What it does not say is null.
 */
final readonly class ActivityFacts
{
    public function __construct(
        public ActivityKey $key,
        public PeriodActivityKind $kind,
        public string $title,
        public DateTimeImmutable $startsAt,
        public ?DateTimeImmutable $endsAt = null,
        public ?string $place = null,
        public ?string $eventId = null,
        public ?string $campaignId = null,
        public ?string $campaignTitle = null,
        public ?string $gameSystemId = null,
        public ?string $gameSystemName = null,
        public ?int $memberCents = null,
        public ?int $nonMemberCents = null,
        public ?PeriodActivityAccess $access = null,
    ) {}

    public function hasPrice(): bool
    {
        return $this->memberCents !== null || $this->nonMemberCents !== null;
    }

    public function ofEvent(string $eventId): self
    {
        return clone ($this, ['eventId' => $eventId]);
    }

    /**
     * Free text of whoever wrote the activity on the website, maybe somebody's home
     */
    public function withoutPlace(): self
    {
        return clone ($this, ['place' => null]);
    }

    /**
     * A tournament takes the place and the price it does not know from the event it is one with
     */
    public function completedWith(self $event): self
    {
        return clone ($this, [
            'place' => $this->place ?? $event->place,
            ...($this->hasPrice() ? [] : ['memberCents' => $event->memberCents, 'nonMemberCents' => $event->nonMemberCents]),
        ]);
    }

    /**
     * What the board does not correct stays as it is
     */
    public function correctedWith(Corrections $corrections): self
    {
        return clone ($this, [
            'title' => $corrections->title ?? $this->title,
            'place' => $corrections->place ?? $this->place,
            'access' => $corrections->access ?? $this->access,
            'memberCents' => $corrections->memberCents ?? $this->memberCents,
            'nonMemberCents' => $corrections->nonMemberCents ?? $this->nonMemberCents,
        ]);
    }
}
