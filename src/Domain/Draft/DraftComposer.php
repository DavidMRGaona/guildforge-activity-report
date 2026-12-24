<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Draft;

use App\Domain\PeriodActivities\AttendanceBasis;
use App\Domain\PeriodActivities\PeriodActivityKind;

/**
 * Works out the draft of a report from what the web answers now and what the report already had. Pure:
 * it neither asks nor stores anything, and what it gives holds figures only.
 *
 * Only a source that answered changes or withdraws its activities. What the others gave before stays
 * as it was and still counts, so a source that fails never makes the report smaller.
 */
final readonly class DraftComposer
{
    /**
     * @param  list<ReportActivity>  $previous  what the report had
     * @param  list<CampaignFigures>  $previousCampaigns  only when they are of the same period
     */
    public function compose(WebReading $web, MembershipBook $membership, array $previous = [], array $previousCampaigns = []): Draft
    {
        $read = [];
        foreach ($web->started as $activity) {
            $read[$activity->facts->key->value()] = $activity;
        }

        $earlier = [];
        foreach ($previous as $activity) {
            $earlier[$activity->facts->key->value()] = $activity;
        }

        $stayed = $this->stayed($web, $earlier, $read);
        $arrangement = Arrangement::of([
            ...array_map(static fn (ReadActivity $activity): ActivityFacts => $activity->facts, array_values($read)),
            ...$this->factsOfCounted($stayed),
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
                $activity->state->counts() ? $this->volunteers($activity->facts->key, $arrangement, $read, $earlier) : $activity->volunteers,
                $activity->state->counts() ? $arrangement->parentOf($activity->facts->key) : null,
            );
        }

        $activities = $this->oneWithItsEvent($activities);

        return new Draft(
            array_values($activities),
            $this->campaigns($web, $activities, $read, $membership, $previousCampaigns),
            $this->totals($web, $activities, $read),
        );
    }

    /**
     * The activities the report had and the web does not give now, with what became of each
     *
     * @param  array<string, ReportActivity>  $earlier
     * @param  array<string, ReadActivity>  $read
     * @return array<string, ReportActivity>
     */
    private function stayed(WebReading $web, array $earlier, array $read): array
    {
        $upcoming = [];
        foreach ($web->upcoming as $facts) {
            $upcoming[$facts->key->value()] = true;
        }

        $stayed = [];
        foreach (array_diff_key($earlier, $read) as $key => $activity) {
            $inPeriod = $web->covers($activity->facts->startsAt);

            $state = match (true) {
                isset($upcoming[$key]) => ActivityState::Upcoming,
                $inPeriod && $web->answered($activity->facts->key->source) => ActivityState::Gone,
                // The row of the other one counts now
                $web->givesAsAnotherKind($activity->facts->key) => ActivityState::Gone,
                // Nobody can tell: what was known of it stays. Also out of the period, or it would count
                // again once the period takes it back
                in_array($activity->state, [ActivityState::Gone, ActivityState::Upcoming], true) => $activity->state,
                ! $inPeriod => ActivityState::OutOfPeriod,
                default => ActivityState::Kept,
            };

            $stayed[$key] = $activity->become($state);
        }

        return $stayed;
    }

    /**
     * @param  array<string, ReportActivity>  $activities
     * @return list<ActivityFacts>
     */
    private function factsOfCounted(array $activities): array
    {
        $facts = [];
        foreach ($activities as $activity) {
            if ($activity->state->counts()) {
                $facts[] = $activity->facts;
            }
        }

        return $facts;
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
     * @param  array<string, ReportActivity>  $activities
     * @param  array<string, ReadActivity>  $read
     */
    private function totals(WebReading $web, array $activities, array $read): DraftTotals
    {
        $count = 0;
        $attendances = $members = $nonMembers = $noData = 0;
        $guestAttendances = $guestVolunteers = 0;
        $withoutAttendance = $withoutVolunteers = 0;
        $people = new DistinctPeople;
        $volunteers = new DistinctPeople;
        $partial = false;
        $bases = [];

        foreach ($activities as $key => $activity) {
            if (! $activity->state->counts()) {
                continue;
            }

            $now = $read[$key] ?? null;
            $partial = $partial || ! $now instanceof ReadActivity;
            $guestVolunteers += $activity->volunteers->guests;

            if ($now?->volunteers instanceof People) {
                $volunteers->add($now->volunteers);
            }

            if (! $activity->isCounted()) {
                continue;
            }

            $count++;

            if ($activity->volunteers->count === null) {
                $withoutVolunteers++;
            } else {
                $volunteers->atLeast($activity->volunteers->count);
            }

            if (! $activity->attendance->isKnown()) {
                $withoutAttendance++;

                continue;
            }

            $attendances += $activity->attendance->total;
            $members += (int) $activity->attendance->members;
            $nonMembers += (int) $activity->attendance->nonMembers;
            $noData += (int) $activity->attendance->noData;
            $guestAttendances += (int) $activity->attendance->guests;
            $bases[$activity->attendance->basis->value] = true;

            // The people read now are not the ones of a figure known before
            if ($now?->attendees instanceof People && ! $activity->attendance->isFromEarlier()) {
                $people->addAccounts($now->attendees);
            } else {
                $partial = true;
            }

            $people->atLeast((int) $activity->attendance->leastPeople);
        }

        $noneKnown = $count > 0 && $withoutAttendance === $count;

        return new DraftTotals(
            activities: $count,
            attendances: $noneKnown ? null : $attendances,
            members: $noneKnown ? null : $members,
            nonMembers: $noneKnown ? null : $nonMembers,
            noData: $noneKnown ? null : $noData,
            withoutAttendance: $withoutAttendance,
            guestAttendances: $noneKnown ? null : $guestAttendances,
            people: $noneKnown ? null : $people->count(),
            volunteers: $count > 0 && $withoutVolunteers === $count ? null : $volunteers->count(),
            guestVolunteers: $guestVolunteers,
            withoutVolunteers: $withoutVolunteers,
            partial: $partial,
            mixed: count($bases) > 1,
            upcoming: $this->upcoming($web, $activities),
            apart: count(array_filter($activities, static fn (ReportActivity $activity): bool => ! $activity->state->counts())),
        );
    }

    /**
     * How many activities of the period are still to come. A game of an event that already started is
     * part of it, not one more.
     *
     * @param  array<string, ReportActivity>  $activities
     */
    private function upcoming(WebReading $web, array $activities): int
    {
        $arrangement = Arrangement::of([...$this->factsOfCounted($activities), ...$web->upcoming]);

        return count(array_filter($web->upcoming, static fn (ActivityFacts $facts): bool => ! $arrangement->parentOf($facts->key) instanceof ActivityKey));
    }

    /**
     * One per campaign with sessions in the report. The people of a campaign whose sessions could not
     * be read are the ones known before, as long as those sessions are the same.
     *
     * @param  array<string, ReportActivity>  $activities
     * @param  array<string, ReadActivity>  $read
     * @param  list<CampaignFigures>  $previous
     * @return list<CampaignFigures>
     */
    private function campaigns(WebReading $web, array $activities, array $read, MembershipBook $membership, array $previous): array
    {
        $before = [];
        foreach ($previous as $campaign) {
            $before[$campaign->source.' '.$campaign->campaignId] = [
                'sessions' => $campaign->sessions,
                'players' => $campaign->players,
                'members' => $campaign->members,
                'nonMembers' => $campaign->nonMembers,
                'noData' => $campaign->noData,
                'guestAttendances' => $campaign->guestAttendances,
                'unidentifiedAttendances' => $campaign->unidentifiedAttendances,
                'partial' => true,
            ];
        }

        $sessions = [];
        foreach ($activities as $activity) {
            if ($activity->state->counts() && $activity->facts->kind === PeriodActivityKind::CampaignSession && $activity->facts->campaignId !== null) {
                $sessions[$activity->facts->key->source.' '.$activity->facts->campaignId][] = $activity;
            }
        }

        $campaigns = [];
        foreach ($sessions as $key => $ofCampaign) {
            usort($ofCampaign, static fn (ReportActivity $a, ReportActivity $b): int => $a->facts->startsAt <=> $b->facts->startsAt);
            $last = array_last($ofCampaign)->facts;
            $known = ($before[$key]['sessions'] ?? 0) === count($ofCampaign) ? $before[$key] : null;
            $players = $web->answered($last->key->source) ? $this->players($ofCampaign, $read, $membership) : $known;

            $campaigns[] = new CampaignFigures(
                source: $last->key->source,
                campaignId: (string) $last->campaignId,
                title: $last->campaignTitle ?? $last->title,
                sessions: count($ofCampaign),
                sessionsInEvents: count(array_filter($ofCampaign, static fn (ReportActivity $session): bool => $session->parent instanceof ActivityKey)),
                players: $players['players'] ?? null,
                members: $players['members'] ?? null,
                nonMembers: $players['nonMembers'] ?? null,
                noData: $players['noData'] ?? null,
                guestAttendances: $players['guestAttendances'] ?? null,
                unidentifiedAttendances: $players['unidentifiedAttendances'] ?? null,
                partial: $players['partial'] ?? false,
            );
        }

        return $campaigns;
    }

    /**
     * @param  list<ReportActivity>  $sessions  from the first to the last
     * @param  array<string, ReadActivity>  $read
     * @return array{players: int, members: int|null, nonMembers: int|null, noData: int|null, guestAttendances: int, unidentifiedAttendances: int, partial: bool}|null
     */
    private function players(array $sessions, array $read, MembershipBook $membership): ?array
    {
        $players = new DistinctPeople;
        $lastDay = [];
        $guestAttendances = $unidentifiedAttendances = 0;
        $known = 0;

        foreach ($sessions as $session) {
            $activity = $read[$session->facts->key->value()] ?? null;

            if (! $activity?->attendees instanceof People) {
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
            return null;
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
