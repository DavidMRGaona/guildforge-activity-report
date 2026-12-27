<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Review;

use App\Domain\PeriodActivities\PeriodActivityKind;
use Modules\ActivityReport\Domain\Draft\ActivityKey;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\Arrangement;
use Modules\ActivityReport\Domain\Draft\AttendanceFigures;
use Modules\ActivityReport\Domain\Draft\CampaignFigures;
use Modules\ActivityReport\Domain\Draft\DistinctPeople;
use Modules\ActivityReport\Domain\Draft\ReportActivity;
use Modules\ActivityReport\Domain\Draft\VolunteerFigures;

/**
 * The activities of a report as they stand now, with what the board says of each over what the web
 * gives, and the only place where they are added up: the panel and both editions ask here.
 *
 * - Hiding an activity, or taking it out of an edition, takes with it whatever is shown within it.
 * - That holds after the event goes: while its row is there and the activity still says to be of that event,
 *   what the board said of the event counts for it, though it stands on its own.
 * - What is within an event still does not add anything: hidden or corrected, the event keeps its
 *   figures, since those people were there. The volunteers of an event, which come from what it holds,
 *   become a minimum when some of that is corrected.
 */
final readonly class ReviewedDraft
{
    /**
     * @param  array<string, ReviewedActivity>  $activities  by key
     * @param  array<string, array<string, Contribution>>  $counted  by key and edition, from the last generation
     */
    private function __construct(
        public array $activities,
        private Arrangement $arrangement,
        private array $counted,
    ) {}

    /**
     * @param  iterable<ReportActivity>  $activities  every one of the report
     * @param  array<string, BoardReview>  $reviews  by key
     * @param  array<string, array<string, Contribution>>  $counted  by key and edition
     */
    public static function of(iterable $activities, array $reviews, array $counted = []): self
    {
        $web = [];
        foreach ($activities as $activity) {
            $web[$activity->facts->key->value()] = $activity;
        }

        $replaced = self::replaced($web);
        $counting = array_filter($web, static fn (ReportActivity $activity, string $key): bool => $activity->state->counts()
            || ($activity->state === ActivityState::Gone && ! isset($replaced[$key]) && ($reviews[$key] ?? null)?->isKept === true), ARRAY_FILTER_USE_BOTH);
        $arrangement = Arrangement::of(array_map(static fn (ReportActivity $activity) => $activity->facts, array_values($counting)));

        $events = [];
        foreach ($web as $activity) {
            if ($activity->facts->kind === PeriodActivityKind::Event) {
                $events[$activity->facts->key->id] = $activity->facts->key;
            }
        }

        $goneEvents = $letGo = [];
        foreach (array_diff_key($web, $counting) as $key => $activity) {
            if ($activity->wasCounted && $activity->facts->eventId !== null) {
                $letGo[($events[$activity->facts->eventId] ?? null)?->value() ?? ''][] = $key;
            }

            if ($activity->facts->kind === PeriodActivityKind::Event) {
                $goneEvents[$activity->facts->key->id] = $activity->facts->key;
            }
        }

        $reviewed = [];
        foreach ($web as $key => $activity) {
            $review = $reviews[$key] ?? new BoardReview;
            $parent = $arrangement->parentOf($activity->facts->key);
            $formerEvent = isset($counting[$key]) && ! $parent instanceof ActivityKey ? $goneEvents[$activity->facts->eventId ?? ''] ?? null : null;
            $holder = $reviews[($parent ?? $formerEvent)?->value() ?? ''] ?? new BoardReview;
            $within = array_map(static fn (ActivityKey $part): string => $part->value(), $arrangement->within($activity->facts->key));

            $reviewed[$key] = new ReviewedActivity(
                web: $activity,
                review: $review,
                facts: $activity->facts->correctedWith($review->corrections),
                attendance: self::attendance($activity, $review, $within, isset($letGo[$key]), $web, $reviews),
                volunteers: self::volunteers($activity, $review, $within, $letGo[$key] ?? [], $web, $reviews),
                counts: isset($counting[$key]),
                parent: $parent,
                editions: isset($counting[$key]) ? array_values(array_filter(
                    Edition::cases(),
                    static fn (Edition $edition): bool => $review->isShownIn($edition) && $holder->isShownIn($edition),
                )) : [],
                isHidden: $review->isHidden || (isset($counting[$key]) && $holder->isHidden),
                isReplaced: isset($replaced[$key]),
                formerEvent: $holder->isShownIn(Edition::External) && $holder->isShownIn(Edition::Members) ? null : $formerEvent,
            );
        }

        return new self($reviewed, $arrangement, $counted);
    }

    /**
     * @return list<ReviewedActivity>
     */
    public function within(ActivityKey $key): array
    {
        return array_map(fn (ActivityKey $part): ReviewedActivity => $this->activities[$part->value()], $this->arrangement->within($key));
    }

    /**
     * What an event that is deleted on closing leaves said of what it had: what the board kept out with it
     * would come out if nobody remembered. Also of what does not count now, which may count once the report
     * is reopened.
     *
     * @return array<string, BoardReview> by key, only of the ones it changes something of
     */
    public function inherited(): array
    {
        $events = [];
        foreach ($this->activities as $activity) {
            if ($activity->facts->kind === PeriodActivityKind::Event && $activity->goesOnClosing()) {
                $events[$activity->facts->key->id] = $activity->review;
            }
        }

        $inherited = [];
        foreach ($this->activities as $key => $activity) {
            $event = $events[$activity->facts->eventId ?? ''] ?? null;

            if (! $event instanceof BoardReview || $activity->goesOnClosing()) {
                continue;
            }

            $own = $activity->review;
            $held = $own->heldBackAs($event);

            if ([$held->isHidden, $held->inExternal, $held->inMembers] !== [$own->isHidden, $own->inExternal, $own->inMembers]) {
                // Where it is now, when nothing had been said of it
                $inherited[$key] = $own->revision === 0 && ! $own->hasInput() ? $held->placed($activity->placement()) : $held;
            }
        }

        return $inherited;
    }

    /**
     * The activities that go in an edition and are not within another: the ones that add to it
     *
     * @return list<ReviewedActivity>
     */
    public function onTheirOwn(Edition $edition, ?PeriodActivityKind $kind = null): array
    {
        return array_values(array_filter($this->activities, static fn (ReviewedActivity $activity): bool => $activity->isOnItsOwn()
            && $activity->isShownIn($edition)
            && (! $kind instanceof PeriodActivityKind || $activity->facts->kind === $kind)));
    }

    /**
     * The attendances of an edition, or only the ones of a kind of activity
     */
    public function sum(Edition $edition, ?PeriodActivityKind $kind = null): AttendanceSum
    {
        return AttendanceSum::of(array_map(static fn (ReviewedActivity $activity): AttendanceFigures => $activity->attendance, $this->onTheirOwn($edition, $kind)));
    }

    public function totals(Edition $edition, DistinctFigures $generated): EditionTotals
    {
        $guestVolunteers = $withoutVolunteers = 0;
        $bases = [];

        foreach (array_keys($this->activities) as $key) {
            $guestVolunteers += $this->contribution($key, $edition)->volunteers === null ? 0 : $this->activities[$key]->volunteers->guests;
        }

        foreach ($this->onTheirOwn($edition) as $activity) {
            $withoutVolunteers += $activity->volunteers->count === null ? 1 : 0;

            if (! $activity->attendance->isKnown()) {
                continue;
            }

            // What the board writes is neither
            if (! $activity->isByHand() && ! $activity->review->corrections->attendance instanceof AttendanceCorrection) {
                $bases[$activity->attendance->basis->value] = true;
            }
        }

        $sum = $this->sum($edition);
        $noVolunteerKnown = $sum->activities > 0 && $withoutVolunteers === $sum->activities;

        return new EditionTotals(
            activities: $sum->activities,
            attendances: $sum->attendances,
            members: $sum->members,
            nonMembers: $sum->nonMembers,
            noData: $sum->noData,
            withoutAttendance: $sum->withoutAttendance,
            guestAttendances: $sum->guestAttendances,
            people: $sum->attendances === null ? null : $this->people($edition, (int) $generated->people),
            volunteers: $noVolunteerKnown ? null : $this->volunteersOf($edition, (int) $generated->volunteers),
            guestVolunteers: $guestVolunteers,
            withoutVolunteers: $withoutVolunteers,
            partial: $generated->partial,
            mixed: count($bases) > 1,
            outdated: $generated->outdated || $this->isOutdated($edition),
        );
    }

    /**
     * What an activity adds now to what only a generation can work out
     */
    public function contribution(string $key, Edition $edition): Contribution
    {
        $activity = $this->activities[$key];
        $holder = $this->holderOf($activity);

        if (! $this->takesPartIn($key, $edition)) {
            return new Contribution;
        }

        $isAttended = $activity->attendance->isKnown() && $activity->isShownIn($edition);
        $isSession = $activity->facts->kind === PeriodActivityKind::CampaignSession && $activity->facts->campaignId !== null;

        return new Contribution(
            people: $isAttended && $activity === $holder ? $activity->attendance->total : null,
            least: $isAttended && $activity === $holder ? $activity->attendance->leastPeople : null,
            // Said of the whole, the figure is not made of the ones of its parts any more
            volunteers: $activity !== $holder && $holder->review->corrections->volunteers !== null ? null : $activity->volunteers->own,
            players: $isAttended && $isSession ? $activity->attendance->total : null,
        );
    }

    /**
     * Whether its people are among the ones of an edition: also when it is hidden within one that is shown
     */
    public function takesPartIn(string $key, Edition $edition): bool
    {
        return $this->activities[$key]->counts && $this->holderOf($this->activities[$key])->isShownIn($edition);
    }

    /**
     * The campaigns with sessions in the edition, as they stand. While its sessions are the ones of the
     * last generation its players are too; otherwise only how many there were at least is still known.
     *
     * @param  list<CampaignFigures>  $generated  of any edition
     * @return list<CampaignFigures>
     */
    public function campaigns(Edition $edition, array $generated): array
    {
        $known = [];
        foreach ($generated as $campaign) {
            if ($campaign->edition === $edition) {
                $known[$campaign->source.' '.$campaign->campaignId] = $campaign;
            }
        }

        $sessions = $this->sessions($edition);
        $campaigns = [];

        foreach ($sessions as $key => $ofCampaign) {
            $last = array_last($ofCampaign)->facts;
            $before = $known[$key] ?? null;
            $figures = new CampaignFigures(
                source: $last->key->source,
                campaignId: (string) $last->campaignId,
                title: $last->campaignTitle ?? $last->title,
                sessions: count($ofCampaign),
                sessionsInEvents: count(array_filter($ofCampaign, static fn (ReviewedActivity $session): bool => $session->parent instanceof ActivityKey)),
                players: $before?->players,
                members: $before?->members,
                nonMembers: $before?->nonMembers,
                noData: $before?->noData,
                guestAttendances: $before?->guestAttendances,
                unidentifiedAttendances: $before?->unidentifiedAttendances,
                partial: $before->partial ?? false,
                edition: $edition,
            );

            $campaigns[] = $this->isCampaignOutdated($key, $edition) ? $this->sinceThen($key, $ofCampaign, $figures) : $figures;
        }

        return $campaigns;
    }

    /**
     * The sessions of each campaign shown in an edition, from the first to the last
     *
     * @return array<string, non-empty-list<ReviewedActivity>> by source and campaign
     */
    public function sessions(Edition $edition): array
    {
        $sessions = [];
        foreach ($this->activities as $activity) {
            if ($activity->isShownIn($edition) && $this->campaignOf($activity) !== null) {
                $sessions[$this->campaignOf($activity)][] = $activity;
            }
        }

        foreach ($sessions as &$ofCampaign) {
            usort($ofCampaign, static fn (ReviewedActivity $a, ReviewedActivity $b): int => $a->facts->startsAt <=> $b->facts->startsAt);
        }

        return $sessions;
    }

    /**
     * @param  non-empty-list<ReviewedActivity>  $sessions
     */
    private function sinceThen(string $campaign, array $sessions, CampaignFigures $before): CampaignFigures
    {
        $changed = 0;
        foreach ($this->activities as $key => $activity) {
            $then = $this->countedThen($key, $before->edition)->players;
            if ($this->campaignOf($activity) === $campaign && $then !== $this->contribution($key, $before->edition)->players) {
                $changed += (int) $then;
            }
        }

        $known = array_filter($sessions, static fn (ReviewedActivity $session): bool => $session->attendance->isKnown());
        $busiest = max([0, ...array_map(static fn (ReviewedActivity $session): int => (int) $session->attendance->leastPeople, array_values($known))]);

        return $before->withPlayersAtLeast($known === [] ? null : DistinctPeople::stillAtLeast((int) $before->players, $changed, $busiest));
    }

    private function isCampaignOutdated(string $campaign, Edition $edition): bool
    {
        return array_any($this->activities, fn (ReviewedActivity $activity, string $key): bool => $this->campaignOf($activity) === $campaign
            && $this->countedThen($key, $edition)->players !== $this->contribution($key, $edition)->players);
    }

    private function campaignOf(ReviewedActivity $activity): ?string
    {
        return $activity->facts->kind === PeriodActivityKind::CampaignSession && $activity->facts->campaignId !== null
            ? $activity->facts->key->source.' '.$activity->facts->campaignId
            : null;
    }

    private function people(Edition $edition, int $before): int
    {
        $taken = $largest = 0;
        foreach (array_keys($this->activities) as $key) {
            $then = $this->countedThen($key, $edition);
            $now = $this->contribution($key, $edition);
            $taken += $then->hasSamePeople($now) ? 0 : (int) $then->people;
            $largest = max($largest, (int) $now->least);
        }

        return DistinctPeople::stillAtLeast($before, $taken, $largest);
    }

    private function volunteersOf(Edition $edition, int $before): int
    {
        $taken = $largest = 0;
        foreach ($this->activities as $key => $activity) {
            $then = $this->countedThen($key, $edition)->volunteers;
            $taken += $then === $this->contribution($key, $edition)->volunteers ? 0 : (int) $then;

            if ($activity->isOnItsOwn() && $activity->isShownIn($edition)) {
                $largest = max($largest, (int) $activity->volunteers->count);
            }
        }

        return DistinctPeople::stillAtLeast($before, $taken, $largest);
    }

    private function isOutdated(Edition $edition): bool
    {
        return array_any(array_keys($this->activities), fn (string $key): bool => $this->countedThen($key, $edition)->toArray() !== $this->contribution($key, $edition)->toArray());
    }

    private function holderOf(ReviewedActivity $activity): ReviewedActivity
    {
        return $activity->parent instanceof ActivityKey ? $this->activities[$activity->parent->value()] : $activity;
    }

    private function countedThen(string $key, Edition $edition): Contribution
    {
        return $this->counted[$key][$edition->value] ?? new Contribution;
    }

    /**
     * What the web no longer gives because the same thing has another row that counts: a game that joined
     * a campaign is one of its sessions now, or will be: one still to come has no row, and the last
     * generation said so
     *
     * @param  array<string, ReportActivity>  $activities
     * @return array<string, true>
     */
    private static function replaced(array $activities): array
    {
        $alive = [];
        foreach ($activities as $activity) {
            if ($activity->state !== ActivityState::Gone) {
                $alive[$activity->facts->key->thing()] = true;
            }
        }

        return array_fill_keys(array_keys(array_filter($activities, static fn (ReportActivity $activity): bool => $activity->state === ActivityState::Gone
            && ($activity->isReplaced || isset($alive[$activity->facts->key->thing()])))), true);
    }

    /**
     * @param  list<string>  $within
     * @param  bool  $hasLetGo  some of what it held no longer counts
     * @param  array<string, ReportActivity>  $web
     * @param  array<string, BoardReview>  $reviews
     */
    private static function attendance(ReportActivity $activity, BoardReview $review, array $within, bool $hasLetGo, array $web, array $reviews): AttendanceFigures
    {
        $correction = $review->corrections->attendance;
        $figures = $correction instanceof AttendanceCorrection ? $activity->attendance->correctedTo($correction) : $activity->attendance;

        // An activity the web and the board count alike still may have somebody twice
        if ($activity->facts->kind !== PeriodActivityKind::Event || $figures->total !== $activity->attendance->total) {
            return $figures;
        }

        $busiest = 0;
        $isAnyChanged = $hasLetGo;
        foreach ($within as $part) {
            $ofPart = ($reviews[$part] ?? null)?->corrections->attendance;
            $isAnyChanged = $isAnyChanged || $ofPart instanceof AttendanceCorrection;
            $busiest = max($busiest, (int) ($ofPart instanceof AttendanceCorrection ? $web[$part]->attendance->correctedTo($ofPart) : $web[$part]->attendance)->leastPeople);
        }

        return $isAnyChanged ? $figures->withBusiest($busiest, $activity->attendance) : $figures;
    }

    /**
     * The ones of an event come from what it holds. Once some of that is corrected, let go or kept, what is
     * left is a minimum.
     *
     * @param  list<string>  $within
     * @param  list<string>  $letGo  what it held when the report was generated and does not count now
     * @param  array<string, ReportActivity>  $web
     * @param  array<string, BoardReview>  $reviews
     */
    private static function volunteers(ReportActivity $activity, BoardReview $review, array $within, array $letGo, array $web, array $reviews): VolunteerFigures
    {
        $corrected = $review->corrections->volunteers;
        if ($corrected !== null) {
            return new VolunteerFigures($corrected, own: $corrected);
        }

        $changed = array_sum(array_map(static fn (string $part): int => (int) $web[$part]->volunteers->own, $letGo));
        $isAnyChanged = $letGo !== [];
        $largest = 0;

        foreach ($within as $part) {
            $ofPart = ($reviews[$part] ?? null)?->corrections->volunteers;
            $largest = max($largest, $ofPart ?? (int) $web[$part]->volunteers->own);

            if ($ofPart !== null) {
                $changed += (int) $web[$part]->volunteers->own;
            }

            $isAnyChanged = $isAnyChanged || $ofPart !== null || ! $web[$part]->wasCounted;
        }

        if (! $isAnyChanged) {
            return $activity->volunteers;
        }

        $count = DistinctPeople::stillAtLeast((int) $activity->volunteers->count, $changed, $largest);

        // Nobody known to run what an event holds is no 0
        return $activity->volunteers->atLeast($count === 0 ? null : $count);
    }
}
