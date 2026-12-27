<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use App\Domain\PeriodActivities\AttendanceBasis;
use App\Domain\PeriodActivities\PeriodActivityKind;
use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\Contribution;
use Modules\ActivityReport\Domain\Review\DistinctFigures;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Domain\Review\ReviewedDraft;

/**
 * Works out the draft of a report from what the web answers now and what the report already had. Pure:
 * it neither asks nor stores anything, and what it gives holds figures only.
 *
 * Only a source that answered changes or withdraws its activities. What the others gave before stays
 * as it was and still counts, so a source that fails never makes the report smaller.
 *
 * Of what the web says that is gone, the place is forgotten unless the board keeps it: it is free text that
 * whoever wrote it took off the website. The title stays until the report is closed, to know which one it is.
 */
final readonly class DraftComposer
{
    /**
     * @param  list<ReportActivity>  $previous  what the report had, the ones added by hand too
     * @param  list<CampaignFigures>  $previousCampaigns  only when they are of the same period
     * @param  array<string, BoardReview>  $reviews  what the board says, by key: read, never changed
     * @param  array<string, array<string, Contribution>>  $counted  what each activity added the last time, by key and edition
     */
    public function compose(WebReading $web, MembershipBook $membership, array $previous = [], array $previousCampaigns = [], array $reviews = [], array $counted = []): Draft
    {
        $rows = EarlierRows::of($previous);
        $earlier = $rows->byKey;
        $web = $web->rememberingEvents($rows);

        $read = [];
        foreach ($web->started as $activity) {
            $read[$activity->facts->key->value()] = $activity;
        }

        $stayed = $this->stayed($web, $earlier, $read, $reviews);
        $forgotten = array_filter($stayed, fn (ReportActivity $activity, string $key): bool => $this->isForgotten($web, $activity, $reviews[$key] ?? null), ARRAY_FILTER_USE_BOTH);
        foreach ($forgotten as $key => $activity) {
            $stayed[$key] = $activity->withFacts($activity->facts->withoutPlace());
        }

        $counting = array_filter($stayed, static fn (ReportActivity $activity, string $key): bool => $activity->state->counts()
            || ($activity->state === ActivityState::Gone && ($reviews[$key] ?? null)?->isKept === true && ! $activity->isReplaced), ARRAY_FILTER_USE_BOTH);
        $arrangement = Arrangement::of([
            ...array_map(static fn (ReadActivity $activity): ActivityFacts => $activity->facts, array_values($read)),
            ...array_map(static fn (ReportActivity $activity): ActivityFacts => $activity->facts, array_values($counting)),
        ]);

        $arrangementWithGone = Arrangement::of([
            ...array_map(static fn (ReadActivity $activity): ActivityFacts => $activity->facts, array_values($read)),
            ...array_map(static fn (ReportActivity $activity): ActivityFacts => $activity->facts, array_values(array_filter(
                $stayed,
                static fn (ReportActivity $activity, string $key): bool => isset($counting[$key]) || ($activity->state === ActivityState::Gone && $activity->facts->kind === PeriodActivityKind::Event),
                ARRAY_FILTER_USE_BOTH,
            ))),
        ]);

        $attendances = $this->attendances($web, $arrangement, $read, $earlier, $stayed, $membership);
        $activities = [];
        foreach ($read as $key => $activity) {
            $activities[$key] = new ReportActivity(
                $activity->facts,
                ActivityState::Current,
                $attendances[$key],
                $this->volunteers($activity->facts->key, $arrangement, $read, $earlier),
                $arrangement->parentOf($activity->facts->key),
            );
        }

        foreach ($stayed as $key => $activity) {
            $activities[$key] = new ReportActivity(
                $activity->facts,
                $activity->state,
                $activity->attendance,
                match (true) {
                    // Also of an event nobody keeps yet: whoever keeps it takes what its games say now
                    $activity->state === ActivityState::Gone && $activity->facts->kind === PeriodActivityKind::Event => $this->lastVolunteers($activity, $arrangementWithGone, $read, $earlier),
                    isset($counting[$key]) => $this->volunteers($activity->facts->key, $arrangement, $read, $earlier),
                    default => $activity->volunteers,
                },
                isset($counting[$key]) ? $arrangement->parentOf($activity->facts->key) : null,
                $activity->isReplaced,
            );
        }

        foreach ($activities as $key => $activity) {
            $activities[$key] = $activity->counted(isset($read[$key]) || isset($counting[$key]));
        }

        $activities = $this->markEscaped($this->oneWithItsEvent($activities), $rows, $reviews);
        $reviewed = ReviewedDraft::of($activities, $reviews);
        $sinceBefore = ReviewedDraft::of($activities, $reviews, $counted);
        $distinct = $campaigns = [];
        foreach (Edition::cases() as $edition) {
            $distinct[$edition->value] = $this->distinct($edition, $reviewed, $read);
            $campaigns = [...$campaigns, ...$this->campaigns($edition, $web, $reviewed, $read, $membership, $sinceBefore->campaigns($edition, $previousCampaigns))];
        }

        return new Draft(
            array_values($activities),
            $campaigns,
            $distinct,
            $this->contributions($reviewed),
            $this->upcoming($web, $reviewed),
            array_filter(
                array_map(static fn (BoardReview $review): BoardReview => $review->forgettingWhatTheWebWrote(), array_intersect_key($reviews, $forgotten)),
                static fn (BoardReview $review, string $key): bool => $review->seen !== $reviews[$key]->seen,
                ARRAY_FILTER_USE_BOTH,
            ),
        );
    }

    /**
     * The activities the report had and the web does not give now, with what became of each
     *
     * @param  array<string, ReportActivity>  $earlier
     * @param  array<string, ReadActivity>  $read
     * @param  array<string, BoardReview>  $reviews
     * @return array<string, ReportActivity>
     */
    private function stayed(WebReading $web, array $earlier, array $read, array $reviews): array
    {
        $upcoming = [];
        foreach ($web->upcoming as $facts) {
            $upcoming[$facts->key->value()] = true;
        }

        $stayed = [];
        foreach (array_diff_key($earlier, $read) as $key => $activity) {
            $inPeriod = $web->covers($activity->facts->startsAt);

            $state = match (true) {
                // The web knows nothing of it, so it can only be left out by the period
                $activity->facts->key->isByHand() => $inPeriod ? ActivityState::Current : ActivityState::OutOfPeriod,
                isset($upcoming[$key]) => ActivityState::Upcoming,
                $inPeriod && $web->answered($activity->facts->key->source) => ActivityState::Gone,
                // The row of the other one counts now
                $web->givesAsAnotherKind($activity->facts->key) => ActivityState::Gone,
                // One the board keeps leaves with the period as any other that counts
                ! $inPeriod && ($reviews[$key] ?? null)?->isKept === true => ActivityState::OutOfPeriod,
                // Nobody can tell: what was known of it stays. Also out of the period, or it would count
                // again once the period takes it back
                in_array($activity->state, [ActivityState::Gone, ActivityState::Upcoming], true) => $activity->state,
                ! $inPeriod => ActivityState::OutOfPeriod,
                default => ActivityState::Kept,
            };

            $stayed[$key] = $activity->become($state)->replaced($state === ActivityState::Gone
                && ($web->givesAsAnotherKind($activity->facts->key) || ($activity->isReplaced && ! $web->answeredOfAnotherKind($activity->facts->key))));
        }

        return $stayed;
    }

    /**
     * Only when the web says now that it is gone, or gives it as something else. One that was gone already
     * waits for its source to answer: a reading that fails erases nothing.
     */
    private function isForgotten(WebReading $web, ReportActivity $activity, ?BoardReview $review): bool
    {
        return $activity->state === ActivityState::Gone
            && $review?->isKept !== true
            && (($web->covers($activity->facts->startsAt) && $web->answered($activity->facts->key->source)) || $web->givesAsAnotherKind($activity->facts->key));
    }

    /**
     * The attendance of everything read now. Events go last: the least people one had looks at what it holds.
     *
     * @param  array<string, ReadActivity>  $read
     * @param  array<string, ReportActivity>  $earlier
     * @param  array<string, ReportActivity>  $stayed
     * @return array<string, AttendanceFigures>
     */
    private function attendances(WebReading $web, Arrangement $arrangement, array $read, array $earlier, array $stayed, MembershipBook $membership): array
    {
        $attendances = array_map(static fn (ReportActivity $activity): AttendanceFigures => $activity->attendance, $stayed);
        $events = [];

        foreach ($read as $key => $activity) {
            if ($activity->facts->kind === PeriodActivityKind::Event) {
                $events[$key] = $activity;

                continue;
            }

            $attendances[$key] = $activity->attendees instanceof People
                ? $this->figuresOf($activity, $activity->attendees, $membership)
                : AttendanceFigures::unknown($activity->unknownBecause ?? AttendanceNotice::NotKnown);
        }

        foreach ($events as $key => $event) {
            $busiest = 0;
            foreach ($arrangement->within($event->facts->key) as $part) {
                $busiest = max($busiest, (int) $attendances[$part->value()]->leastPeople);
            }

            $attendances[$key] = $this->attendanceOfEvent($web, $event, $busiest, $membership, $earlier[$key] ?? null);
        }

        return $attendances;
    }

    /**
     * An event joins the people of several modules. When it cannot be read, the figure known before stays
     * whole and says so. So it does when there are fewer people than before and a module that could tell
     * some of them does not run now: nobody can say whether they are missing or withdrew. With as many or
     * more the new one is taken, so a module off for good does not freeze the event.
     */
    private function attendanceOfEvent(WebReading $web, ReadActivity $event, int $busiestWithin, MembershipBook $membership, ?ReportActivity $earlier): AttendanceFigures
    {
        $before = $earlier?->attendance->isKnown() === true ? $earlier->attendance : null;

        if ($before instanceof AttendanceFigures && $event->unknownBecause === AttendanceNotice::Unreadable) {
            return $before->fromEarlier(AttendanceNotice::Earlier);
        }

        $isAnyMissing = $before instanceof AttendanceFigures && array_diff($before->modules, $web->participantModules) !== [];

        if ($isAnyMissing && ($event->attendees?->count() ?? 0) < $before->total) {
            return $before->fromEarlier(AttendanceNotice::ModuleMissing);
        }

        return $event->attendees instanceof People
            ? $this->figuresOf($event, $event->attendees, $membership)->ofEvent(DistinctPeople::leastOfEvent($event->attendees, $busiestWithin), $web->participantModules)
            : AttendanceFigures::unknown($event->unknownBecause ?? AttendanceNotice::NotKnown);
    }

    private function figuresOf(ReadActivity $activity, People $attendees, MembershipBook $membership): AttendanceFigures
    {
        return AttendanceFigures::of($attendees, $activity->basis, static fn (string $account) => $membership->statusOf($account, $activity->day));
    }

    /**
     * Whoever ran an activity, or anything within it that still counts, each once. Of a part that is not
     * read now only how many ran it is known.
     *
     * @param  array<string, ReadActivity>  $read
     * @param  array<string, ReportActivity>  $earlier
     */
    private function volunteers(ActivityKey $key, Arrangement $arrangement, array $read, array $earlier): VolunteerFigures
    {
        $within = $arrangement->within($key);
        $people = new DistinctPeople;
        $groups = 0;
        $comparable = true;
        $partial = false;
        $holdsAnEvent = false;

        foreach ([$key, ...$within] as $part) {
            $now = $read[$part->value()] ?? null;
            $before = $earlier[$part->value()] ?? null;
            $isEvent = ($now->facts ?? $before?->facts)?->kind === PeriodActivityKind::Event;
            $holdsAnEvent = $holdsAnEvent || $isEvent;

            if ($now?->volunteers instanceof People) {
                $people->add($now->volunteers);
                $comparable = $comparable && $now->volunteers->withoutAccount() === 0;
                $groups++;
            } elseif (! $now instanceof ReadActivity && $before?->volunteers->own !== null) {
                $people->atLeast($before->volunteers->own);
                $comparable = false;
                $groups++;
                // Its source may have more to say of the whole
                $partial = $partial || $within !== [];
            } elseif (! $isEvent) {
                // An event never says who organizes it, but a game or a tournament usually does
                $partial = true;
            }
        }

        $itself = $read[$key->value()] ?? null;
        $before = $earlier[$key->value()] ?? null;
        $own = $itself instanceof ReadActivity ? $itself->volunteers?->count() : $before?->volunteers->own;
        $guests = $itself instanceof ReadActivity ? $itself->volunteers->guests ?? 0 : $before->volunteers->guests ?? 0;

        // Nobody known to run what an event holds is no 0: somebody organized the event
        return $groups === 0 || ($holdsAnEvent && $people->count() === 0)
            ? new VolunteerFigures(null, own: $own, guests: $guests)
            : new VolunteerFigures($people->count(), $partial || ($groups > 1 && ! $comparable), $own, $guests);
    }

    /**
     * Of an event the web no longer gives: whoever runs what still says to be of it, or, when nothing does,
     * the ones last known
     *
     * @param  array<string, ReadActivity>  $read
     * @param  array<string, ReportActivity>  $earlier
     */
    private function lastVolunteers(ReportActivity $event, Arrangement $arrangement, array $read, array $earlier): VolunteerFigures
    {
        $now = $this->volunteers($event->facts->key, $arrangement, $read, $earlier);

        return match (true) {
            $now->count === null => $event->volunteers,
            $now->count < (int) $event->volunteers->count => $now->atLeast($now->count),
            default => $now,
        };
    }

    /**
     * What the board kept out of an edition, and is in it now although the board said nothing else: it left
     * the one it was within, or the web gives it as something else, which is another row. Nobody can tell
     * from here that it should stay out, so it is marked until the board says something of it. The mark goes
     * on to another row only when the board keeps that one out of nothing: a game that was a session for a
     * while is back as the board left it.
     *
     * @param  array<string, ReportActivity>  $activities
     * @param  array<string, BoardReview>  $reviews
     * @return array<string, ReportActivity>
     */
    private function markEscaped(array $activities, EarlierRows $rows, array $reviews): array
    {
        $before = ReviewedDraft::of($rows->byKey, $reviews)->activities;

        foreach (ReviewedDraft::of($activities, $reviews)->activities as $key => $now) {
            $then = $before[$rows->ofTheSame($now->facts->key)?->facts->key->value() ?? ''] ?? null;
            if (! $then instanceof ReviewedActivity || ! $now->counts) {
                continue;
            }

            $came = array_any($now->editions, static fn (Edition $edition): bool => ! ($then->counts ? $then->isShownIn($edition) : $then->review->isShownIn($edition)));
            $mayInherit = $then->facts->key->value() === $key || ($now->review->isShownIn(Edition::External) && $now->review->isShownIn(Edition::Members));
            $isStillOut = $then->web->hasEscaped && $mayInherit && array_all(Edition::cases(), static fn (Edition $edition): bool => $now->isShownIn($edition) === $now->review->isShownIn($edition));
            $activities[$key] = $activities[$key]->escaped($came || $isStillOut);
        }

        return $activities;
    }

    /**
     * A tournament that is one with its event takes from it the place and the price it does not know
     *
     * @param  array<string, ReportActivity>  $activities
     * @return array<string, ReportActivity>
     */
    private function oneWithItsEvent(array $activities): array
    {
        foreach ($activities as $activity) {
            $tournament = $activity->facts->kind === PeriodActivityKind::Event ? $activities[$activity->parent?->value() ?? ''] ?? null : null;

            if ($tournament instanceof ReportActivity) {
                $activities[$tournament->facts->key->value()] = $tournament->withFacts($tournament->facts->completedWith($activity->facts));
            }
        }

        return $activities;
    }

    /**
     * The different people and volunteers of an edition. Whoever attended an activity whose attendees the
     * board counts otherwise is not known, so it adds only its figure; as does one that is not read now.
     *
     * @param  array<string, ReadActivity>  $read
     */
    private function distinct(Edition $edition, ReviewedDraft $reviewed, array $read): DistinctFigures
    {
        $people = new DistinctPeople;
        $volunteers = new DistinctPeople;
        $partial = false;
        $isAnyKnown = $isAnyVolunteerKnown = false;

        foreach ($reviewed->activities as $key => $activity) {
            $adds = $reviewed->contribution($key, $edition);
            $now = $read[$key] ?? null;
            $partial = $partial || (! $now instanceof ReadActivity && $reviewed->takesPartIn($key, $edition));

            if ($adds->volunteers !== null) {
                $isAnyVolunteerKnown = true;

                if ($now?->volunteers instanceof People && $now->volunteers->count() === $adds->volunteers) {
                    $volunteers->add($now->volunteers);
                } else {
                    $volunteers->atLeast($adds->volunteers);
                }
            }

            if (! $activity->isOnItsOwn() || ! $activity->isShownIn($edition)) {
                continue;
            }

            if ($activity->volunteers->count !== null) {
                $isAnyVolunteerKnown = true;
                $volunteers->atLeast($activity->volunteers->count);
            }

            if ($adds->least === null) {
                continue;
            }

            $isAnyKnown = true;

            if ($this->isWhoeverWasRead($activity, $now)) {
                $people->addAccounts($now->attendees);
            } else {
                $partial = true;
            }

            $people->atLeast($adds->least);
        }

        return new DistinctFigures($isAnyKnown ? $people->count() : null, $isAnyVolunteerKnown ? $volunteers->count() : null, $partial);
    }

    /**
     * Whether the people read now are the ones of the figure: not when it is of an earlier generation,
     * nor when the board says that there were more or fewer
     *
     * @phpstan-assert-if-true !null $now
     * @phpstan-assert-if-true People $now->attendees
     */
    private function isWhoeverWasRead(ReviewedActivity $activity, ?ReadActivity $now): bool
    {
        return $now?->attendees instanceof People
            && ! $activity->web->attendance->isFromEarlier()
            && $activity->attendance->total === $activity->web->attendance->total;
    }

    /**
     * @return array<string, array<string, Contribution>> by key and edition
     */
    private function contributions(ReviewedDraft $reviewed): array
    {
        $contributions = [];
        foreach (array_keys($reviewed->activities) as $key) {
            foreach (Edition::cases() as $edition) {
                $contributions[$key][$edition->value] = $reviewed->contribution($key, $edition);
            }
        }

        return $contributions;
    }

    /**
     * How many activities of the period are still to come. A game of an event that already started is
     * part of it, not one more.
     */
    private function upcoming(WebReading $web, ReviewedDraft $reviewed): int
    {
        $counting = array_filter($reviewed->activities, static fn (ReviewedActivity $activity): bool => $activity->counts);
        $arrangement = Arrangement::of([...array_map(static fn (ReviewedActivity $activity): ActivityFacts => $activity->web->facts, array_values($counting)), ...$web->upcoming]);

        return count(array_filter($web->upcoming, static fn (ActivityFacts $facts): bool => ! $arrangement->parentOf($facts->key) instanceof ActivityKey));
    }

    /**
     * One per campaign with sessions in the edition. The people of a campaign whose sessions could not
     * be read are what is still true of the ones known before.
     *
     * @param  array<string, ReadActivity>  $read
     * @param  list<CampaignFigures>  $previous  of the edition, as they stand now
     * @return list<CampaignFigures>
     */
    private function campaigns(Edition $edition, WebReading $web, ReviewedDraft $reviewed, array $read, MembershipBook $membership, array $previous): array
    {
        $campaigns = [];
        foreach ($reviewed->sessions($edition) as $key => $ofCampaign) {
            $last = array_last($ofCampaign)->facts;
            $kept = $this->campaignOf($key, $previous);

            if (! $web->answered($last->key->source) && $kept instanceof CampaignFigures) {
                $campaigns[] = $kept->kept();

                continue;
            }

            $players = $this->players($ofCampaign, $read, $membership);

            $campaigns[] = new CampaignFigures(
                source: $last->key->source,
                campaignId: (string) $last->campaignId,
                title: $last->campaignTitle ?? $last->title,
                sessions: count($ofCampaign),
                sessionsInEvents: count(array_filter($ofCampaign, static fn (ReviewedActivity $session): bool => $session->parent instanceof ActivityKey)),
                players: $players['players'] ?? null,
                members: $players['members'] ?? null,
                nonMembers: $players['nonMembers'] ?? null,
                noData: $players['noData'] ?? null,
                guestAttendances: $players['guestAttendances'] ?? null,
                unidentifiedAttendances: $players['unidentifiedAttendances'] ?? null,
                partial: $players['partial'] ?? false,
                edition: $edition,
            );
        }

        return $campaigns;
    }

    /**
     * @param  list<CampaignFigures>  $campaigns
     */
    private function campaignOf(string $key, array $campaigns): ?CampaignFigures
    {
        return array_find($campaigns, static fn (CampaignFigures $campaign): bool => $campaign->source.' '.$campaign->campaignId === $key);
    }

    /**
     * How many there were in a session the board counts otherwise is known, but not who they were
     *
     * @param  list<ReviewedActivity>  $sessions  from the first to the last
     * @param  array<string, ReadActivity>  $read
     * @return array{players: int, members: int|null, nonMembers: int|null, noData: int|null, guestAttendances: int|null, unidentifiedAttendances: int|null, partial: bool}|null
     */
    private function players(array $sessions, array $read, MembershipBook $membership): ?array
    {
        $players = new DistinctPeople;
        $lastDay = [];
        $guestAttendances = $unidentifiedAttendances = 0;
        $known = 0;
        $uncertain = false;

        foreach ($sessions as $session) {
            $activity = $read[$session->facts->key->value()] ?? null;

            if (! $this->isWhoeverWasRead($session, $activity)) {
                if ($session->attendance->isKnown()) {
                    $players->atLeast((int) $session->attendance->leastPeople);
                    $uncertain = true;
                }

                continue;
            }

            $known++;
            $players->add($activity->attendees);
            $guestAttendances += $activity->attendees->guests;
            $unidentifiedAttendances += $activity->attendees->unidentified;

            foreach ($activity->attendees->accounts as $account) {
                $lastDay[$account] = $activity->day;
            }
        }

        if ($known === 0) {
            return $uncertain
                ? ['players' => $players->count(), 'members' => null, 'nonMembers' => null, 'noData' => null, 'guestAttendances' => null, 'unidentifiedAttendances' => null, 'partial' => true]
                : null;
        }

        $withAccount = AttendanceFigures::of(
            new People(array_map(strval(...), array_keys($lastDay))),
            AttendanceBasis::Actual,
            static fn (string $account) => $membership->statusOf($account, $lastDay[$account]),
        );

        return [
            'players' => $players->count(),
            'members' => $withAccount->members,
            'nonMembers' => $withAccount->nonMembers,
            'noData' => $withAccount->noData,
            'guestAttendances' => $guestAttendances,
            'unidentifiedAttendances' => $unidentifiedAttendances,
            'partial' => $known < count($sessions) || ($known > 1 && $guestAttendances + $unidentifiedAttendances > 0),
        ];
    }
}
