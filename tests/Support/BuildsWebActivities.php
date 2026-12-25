<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Support;

use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\PeriodActivities\AttendanceBasis;
use App\Domain\PeriodActivities\PeriodActivityKind;
use DateTimeImmutable;
use Modules\ActivityReport\Domain\Draft\ActivityFacts;
use Modules\ActivityReport\Domain\Draft\ActivityKey;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\AttendanceFigures;
use Modules\ActivityReport\Domain\Draft\AttendanceNotice;
use Modules\ActivityReport\Domain\Draft\Draft;
use Modules\ActivityReport\Domain\Draft\DraftComposer;
use Modules\ActivityReport\Domain\Draft\MembershipBook;
use Modules\ActivityReport\Domain\Draft\People;
use Modules\ActivityReport\Domain\Draft\ReadActivity;
use Modules\ActivityReport\Domain\Draft\ReportActivity;
use Modules\ActivityReport\Domain\Draft\VolunteerFigures;
use Modules\ActivityReport\Domain\Draft\WebReading;
use Modules\ActivityReport\Domain\Review\AttendanceCorrection;
use Modules\ActivityReport\Domain\Review\BoardReview;
use Modules\ActivityReport\Domain\Review\Contribution;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\EditionTotals;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Domain\Review\ReviewedDraft;

/**
 * What the web answers, in few words: accounts are written by a letter, since the domain only
 * compares them.
 */
trait BuildsWebActivities
{
    private const string EVENTS = 'core.event';

    private const string GAMES = 'game-tables.table';

    private const string SESSIONS = 'game-tables.campaign_session';

    private const string TOURNAMENTS = 'tournaments.tournament';

    private function event(string $id, ?People $attendees, string $day = '2026-03-14', AttendanceNotice $otherwise = AttendanceNotice::NobodyRecorded): ReadActivity
    {
        $facts = $this->facts(self::EVENTS, $id, PeriodActivityKind::Event, $day, memberCents: 500, nonMemberCents: 700, place: 'Local');

        return $attendees instanceof People
            ? ReadActivity::attendedBy($facts, $day, AttendanceBasis::ConfirmedRegistrations, $attendees, null)
            : ReadActivity::withoutAttendance($facts, $day, $otherwise, null);
    }

    private function game(string $id, People $attendees, ?People $volunteers = null, ?string $event = null, string $day = '2026-03-14'): ReadActivity
    {
        return ReadActivity::attendedBy($this->facts(self::GAMES, $id, PeriodActivityKind::GameSession, $day, $event), $day, AttendanceBasis::Actual, $attendees, $volunteers);
    }

    private function tournament(string $id, People $attendees, ?People $volunteers = null, ?string $event = null, string $day = '2026-03-14'): ReadActivity
    {
        return ReadActivity::attendedBy($this->facts(self::TOURNAMENTS, $id, PeriodActivityKind::Tournament, $day, $event), $day, AttendanceBasis::Actual, $attendees, $volunteers);
    }

    private function campaignSession(string $id, ?People $attendees, string $campaign, ?string $event = null, string $day = '2026-03-14'): ReadActivity
    {
        $facts = $this->facts(self::SESSIONS, $id, PeriodActivityKind::CampaignSession, $day, $event, $campaign);

        return $attendees instanceof People
            ? ReadActivity::attendedBy($facts, $day, AttendanceBasis::Actual, $attendees, new People(['dm']))
            : ReadActivity::withoutAttendance($facts, $day, AttendanceNotice::NotKnown, new People(['dm']));
    }

    /**
     * As the web gives it once its event is deleted: it goes on, and no longer says which one it was of
     */
    private function withoutEvent(ReadActivity $activity): ReadActivity
    {
        $facts = $activity->facts;
        $loose = $this->facts($facts->key->source, $facts->key->id, $facts->kind, $activity->day, null, $facts->campaignId);

        return $activity->attendees instanceof People
            ? ReadActivity::attendedBy($loose, $activity->day, AttendanceBasis::Actual, $activity->attendees, $activity->volunteers)
            : ReadActivity::withoutAttendance($loose, $activity->day, AttendanceNotice::NotKnown, $activity->volunteers);
    }

    private function facts(string $source, string $id, PeriodActivityKind $kind, string $day, ?string $event = null, ?string $campaign = null, ?int $memberCents = null, ?int $nonMemberCents = null, ?string $place = null): ActivityFacts
    {
        return new ActivityFacts(
            key: new ActivityKey($source, $id),
            kind: $kind,
            title: ucfirst($id),
            startsAt: new DateTimeImmutable($day.' 10:00:00'),
            place: $place,
            eventId: $event,
            campaignId: $campaign,
            campaignTitle: $campaign === null ? null : 'Campaña '.$campaign,
            memberCents: $memberCents,
            nonMemberCents: $nonMemberCents,
        );
    }

    /**
     * Read with every source answering unless told which ones did
     *
     * @param  list<ReadActivity>  $started
     * @param  list<ActivityFacts>  $upcoming
     * @param  list<string>  $answered
     * @param  list<string>  $modules  the ones that run and give people of events
     * @param  array<string, BoardReview>  $reviews
     */
    private function compose(array $started, array $upcoming = [], ?Draft $before = null, array $answered = [self::EVENTS, self::GAMES, self::SESSIONS, self::TOURNAMENTS], ?MembershipBook $membership = null, string $until = '2027-01-01', array $modules = ['event-registrations', 'game-tables'], array $reviews = []): Draft
    {
        return new DraftComposer()->compose(
            new WebReading($answered, $started, $upcoming, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable($until), $modules),
            $membership ?? $this->membership(),
            $before->activities ?? [],
            $before->campaigns ?? [],
            $reviews,
            $before->counted ?? [],
        );
    }

    /**
     * As they stand, with whatever the board says since the report was generated
     *
     * @param  array<string, BoardReview>  $reviews
     */
    private function totals(Draft $draft, array $reviews = [], Edition $edition = Edition::External): EditionTotals
    {
        return $this->reviewed($draft, $reviews)->totals($edition, $draft->distinct[$edition->value]);
    }

    /**
     * @param  array<string, BoardReview>  $reviews
     */
    private function reviewed(Draft $draft, array $reviews = []): ReviewedDraft
    {
        return ReviewedDraft::of($draft->activities, $reviews, $draft->counted);
    }

    private function withManual(Draft $draft, int $attendees, ?int $volunteers = null, string $id = 'by-hand'): Draft
    {
        $manual = new ReportActivity(
            new ActivityFacts(new ActivityKey(ActivityKey::BY_HAND, $id), PeriodActivityKind::Event, 'Mesa redonda', new DateTimeImmutable('2026-03-20 18:00')),
            ActivityState::Current,
            AttendanceFigures::unknown(AttendanceNotice::NotKnown)->correctedTo(AttendanceCorrection::of($attendees)),
            new VolunteerFigures($volunteers, own: $volunteers),
        );

        return new Draft([...$draft->activities, $manual], $draft->campaigns, $draft->distinct, $draft->counted, $draft->upcoming);
    }

    /**
     * Deleted for good, with what it had added taken away
     */
    private function withoutManual(Draft $draft, string $id): Draft
    {
        $key = ActivityKey::BY_HAND.' '.$id;
        $distinct = [];
        foreach (Edition::cases() as $edition) {
            $distinct[$edition->value] = $draft->distinct[$edition->value]->without($draft->counted[$key][$edition->value] ?? new Contribution);
        }

        return new Draft(
            array_values(array_filter($draft->activities, static fn (ReportActivity $activity): bool => $activity->facts->key->value() !== $key)),
            $draft->campaigns,
            $distinct,
            array_diff_key($draft->counted, [$key => true]),
            $draft->upcoming,
        );
    }

    private function apart(Draft $draft): int
    {
        return count(array_filter($this->reviewed($draft)->activities, static fn (ReviewedActivity $activity): bool => ! $activity->counts));
    }

    /**
     * a, b and c are members every day, x and y are not, and nobody knows about any other
     */
    private function membership(): MembershipBook
    {
        $book = new MembershipBook;
        foreach (['2026-03-14', '2026-04-10', '2026-05-20'] as $day) {
            $book->write($day, [
                ...array_fill_keys(['a', 'b', 'c'], AssociationMembershipStatus::Member),
                ...array_fill_keys(['x', 'y'], AssociationMembershipStatus::NotMember),
            ]);
        }

        return $book;
    }

    private function find(Draft $draft, string $id): ReportActivity
    {
        $activity = array_find($draft->activities, static fn (ReportActivity $activity): bool => $activity->facts->key->id === $id);
        $this->assertInstanceOf(ReportActivity::class, $activity, "There is no activity {$id}");

        return $activity;
    }

    /**
     * @return array<string, int|null>
     */
    private function attendanceOf(Draft $draft, string $id): array
    {
        $attendance = $this->find($draft, $id)->attendance;

        return ['total' => $attendance->total, 'members' => $attendance->members, 'nonMembers' => $attendance->nonMembers, 'noData' => $attendance->noData];
    }
}
