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
     * @param  list<CampaignFigures>  $previousCampaigns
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

        $activities = [];
        foreach ($read as $key => $activity) {
            $activities[$key] = new ReportActivity(
                $activity->facts,
                ActivityState::Current,
                $this->attendance($activity, $membership, $earlier[$key] ?? null),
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
                ! $inPeriod => ActivityState::OutOfPeriod,
                $web->answered($activity->facts->key->source) => ActivityState::Gone,
                // Nobody can tell: what was known of it stays
                in_array($activity->state, [ActivityState::Gone, ActivityState::Upcoming], true) => $activity->state,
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
     * The attendance of an event that cannot be read this time stays as it was, and says so
     */
    private function attendance(ReadActivity $activity, MembershipBook $membership, ?ReportActivity $earlier): AttendanceFigures
    {
        if ($activity->attendees instanceof People) {
            return AttendanceFigures::of($activity->attendees, $activity->basis, static fn (string $account) => $membership->statusOf($account, $activity->day));
        }

        if ($activity->unknownBecause === AttendanceNotice::Unreadable && $earlier?->attendance->isKnown() === true) {
            return $earlier->attendance->fromEarlier();
        }

        return AttendanceFigures::unknown($activity->unknownBecause ?? AttendanceNotice::NotKnown);
    }

    /**
     * Whoever ran an activity, or anything within it, each once. An activity read now and another that
     * could not be read cannot be compared, so the figure known before is the least there were.
     *
     * @param  array<string, ReadActivity>  $read
     * @param  array<string, ReportActivity>  $earlier
     */
    private function volunteers(ActivityKey $key, Arrangement $arrangement, array $read, array $earlier): VolunteerFigures
    {
        $within = $arrangement->within($key);

        if ($within === [] && ! isset($read[$key->value()]) && isset($earlier[$key->value()])) {
            return $earlier[$key->value()]->volunteers;
        }

        $people = new DistinctPeople;
        $known = false;
        $partial = false;
        $groups = 0;
        $someoneWithoutAccount = false;
        $itself = $read[$key->value()] ?? null;
        $guests = $itself instanceof ReadActivity ? $itself->volunteers->guests ?? 0 : $earlier[$key->value()]->volunteers->guests ?? 0;

        foreach ([$key, ...$within] as $part) {
            $now = $read[$part->value()] ?? null;

            if (! $now instanceof ReadActivity) {
                $before = $earlier[$part->value()] ?? null;
                $count = $before?->volunteers->count;
                $partial = true;

                if ($count !== null) {
                    $people->atLeast($count);
                    $known = true;
                }

                continue;
            }

            if ($now->volunteers instanceof People) {
                $people->add($now->volunteers);
                $known = true;
                $groups++;
                $someoneWithoutAccount = $someoneWithoutAccount || $now->volunteers->withoutAccount() > 0;
            } elseif ($now->facts->kind !== PeriodActivityKind::Event) {
                // An event never says who organizes it, but a game or a tournament usually does
                $partial = true;
            }
        }

        // Something within could not be read: whoever ran it was in the figure of the whole
        $whole = $earlier[$key->value()] ?? null;
        if (array_any($within, static fn (ActivityKey $part): bool => ! isset($read[$part->value()])) && $whole?->volunteers->count !== null) {
            $people->atLeast($whole->volunteers->count);
            $known = true;
        }

        return $known ? new VolunteerFigures($people->count(), $partial || ($groups > 1 && $someoneWithoutAccount), $guests) : new VolunteerFigures(null);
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

            if ($now?->attendees instanceof People) {
                $people->add($now->attendees);
            } else {
                $partial = true;
            }

            $people->atLeast($activity->attendance->total);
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
     * be read are the ones known before.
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
                'players' => $campaign->players,
                'members' => $campaign->members,
                'nonMembers' => $campaign->nonMembers,
                'noData' => $campaign->noData,
                'guestAttendances' => $campaign->guestAttendances,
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
            $players = $web->answered($last->key->source) ? $this->players($ofCampaign, $read, $membership) : $before[$key] ?? null;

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
                partial: $players['partial'] ?? false,
            );
        }

        return $campaigns;
    }

    /**
     * @param  list<ReportActivity>  $sessions  from the first to the last
     * @param  array<string, ReadActivity>  $read
     * @return array{players: int, members: int|null, nonMembers: int|null, noData: int|null, guestAttendances: int, partial: bool}|null
     */
    private function players(array $sessions, array $read, MembershipBook $membership): ?array
    {
        $players = new DistinctPeople;
        $lastDay = [];
        $guestAttendances = 0;
        $someoneWithoutAccount = false;
        $known = 0;

        foreach ($sessions as $session) {
            $activity = $read[$session->facts->key->value()] ?? null;

            if (! $activity?->attendees instanceof People) {
                continue;
            }

            $known++;
            $players->add($activity->attendees);
            $guestAttendances += $activity->attendees->guests;
            $someoneWithoutAccount = $someoneWithoutAccount || $activity->attendees->withoutAccount() > 0;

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
            'partial' => $known < count($sessions) || ($known > 1 && $someoneWithoutAccount),
        ];
    }
}
