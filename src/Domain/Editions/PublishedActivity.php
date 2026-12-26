<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Editions;

use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use DateTimeImmutable;
use Modules\ActivityReport\Domain\Draft\ActivityKey;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Domain\Review\ReviewedDraft;

/**
 * An activity as an edition tells it, with what the board says and nothing else: neither what the web said,
 * nor any notice of the draft, nor anything of another activity that is not in the edition. What is not
 * known is null, never a 0.
 */
final readonly class PublishedActivity
{
    /**
     * @param  int|null  $members  null too when of nobody it is known
     * @param  bool  $isVolunteersMinimum  there may have been more
     * @param  bool  $areVolunteersByTheBoard  written on the activity itself, so exact
     * @param  bool  $isWithin  it is part of another activity of the edition, and is not added up apart
     * @param  string|null  $event  the event it is of, when it goes in the edition
     * @param  array<string, int>  $included  how many of each kind it holds, by PeriodActivityKind
     */
    private function __construct(
        public PeriodActivityKind $kind,
        public string $title,
        public DateTimeImmutable $startsAt,
        public ?DateTimeImmutable $endsAt,
        public ?string $place,
        public ?PeriodActivityAccess $access,
        public ?int $memberCents,
        public ?int $nonMemberCents,
        public ?string $description,
        public ?string $campaign,
        public ?string $gameSystem,
        public ?int $attendees,
        public ?int $members,
        public ?int $nonMembers,
        public ?int $noData,
        public HowCounted $howCounted,
        public ?int $volunteers,
        public bool $isVolunteersMinimum,
        public bool $areVolunteersByTheBoard,
        public bool $isWithin,
        public ?string $event,
        public array $included,
    ) {}

    public static function of(ReviewedActivity $activity, Edition $edition, ReviewedDraft $draft): self
    {
        $facts = $activity->facts;
        $attendance = $activity->attendance;
        $within = array_filter($draft->within($facts->key), static fn (ReviewedActivity $part): bool => $part->isShownIn($edition));
        // A tournament and its event are one activity, told as the tournament
        $event = $activity->parent instanceof ActivityKey
            ? $draft->activities[$activity->parent->value()]
            : array_find($within, static fn (ReviewedActivity $part): bool => $part->facts->kind === PeriodActivityKind::Event);

        $included = [];
        foreach ($within as $part) {
            if ($part->facts->kind !== PeriodActivityKind::Event) {
                $included[$part->facts->kind->value] = ($included[$part->facts->kind->value] ?? 0) + 1;
            }
        }

        return new self(
            kind: $facts->kind,
            title: $facts->title,
            startsAt: $facts->startsAt,
            endsAt: $facts->endsAt,
            place: $facts->place,
            access: $facts->access,
            memberCents: $facts->memberCents,
            nonMemberCents: $facts->nonMemberCents,
            description: $activity->review->corrections->description,
            campaign: $facts->campaignTitle,
            gameSystem: $facts->gameSystemName,
            attendees: $attendance->total,
            members: $attendance->isSplitUnknown() ? null : $attendance->members,
            nonMembers: $attendance->isSplitUnknown() ? null : $attendance->nonMembers,
            noData: $attendance->noData,
            howCounted: HowCounted::of($activity),
            volunteers: $activity->volunteers->count,
            isVolunteersMinimum: $activity->volunteers->partial && $activity->volunteers->count !== null,
            areVolunteersByTheBoard: $activity->volunteers->count !== null && ($activity->isByHand() || $activity->review->corrections->volunteers !== null),
            isWithin: $activity->parent instanceof ActivityKey,
            event: $event?->facts->title,
            included: $included,
        );
    }
}
