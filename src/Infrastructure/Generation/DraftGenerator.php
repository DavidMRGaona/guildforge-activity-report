<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Infrastructure\Generation;

use App\Application\Authorization\DTOs\MemberMovementDTO;
use App\Application\Authorization\Services\AssociationMemberHistoryInterface;
use App\Application\EventParticipants\Services\EventParticipantsInterface;
use App\Application\EventParticipants\Services\EventParticipantSourceRegistryInterface;
use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Application\PeriodActivities\DTOs\ActivityPeopleDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivitiesResultDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivitySourceResultDTO;
use App\Application\PeriodActivities\Services\PeriodActivitiesInterface;
use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;
use App\Application\PeriodTotals\DTOs\PeriodTotalsResultDTO;
use App\Application\PeriodTotals\DTOs\PeriodTotalsSourceResultDTO;
use App\Application\PeriodTotals\Enums\PeriodTotalsOutcome;
use App\Application\PeriodTotals\Services\PeriodTotalsInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use App\Domain\Authorization\Exceptions\AssociationMemberHistoryUnavailableException;
use App\Domain\Authorization\ValueObjects\AgeBands;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Authorization\ValueObjects\MembershipPeriod;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Domain\PeriodActivities\AttendanceBasis;
use App\Domain\PeriodActivities\PeriodActivityKind;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use DateTimeImmutable;
use Modules\ActivityReport\Application\Services\DraftGeneratorInterface;
use Modules\ActivityReport\Application\Services\ReportSettingsServiceInterface;
use Modules\ActivityReport\Domain\Draft\ActivityFacts;
use Modules\ActivityReport\Domain\Draft\ActivityKey;
use Modules\ActivityReport\Domain\Draft\AttendanceNotice;
use Modules\ActivityReport\Domain\Draft\DraftComposer;
use Modules\ActivityReport\Domain\Draft\EarlierDraft;
use Modules\ActivityReport\Domain\Draft\GeneratedDraft;
use Modules\ActivityReport\Domain\Draft\InternalLife;
use Modules\ActivityReport\Domain\Draft\InternalSource;
use Modules\ActivityReport\Domain\Draft\InternalTotal;
use Modules\ActivityReport\Domain\Draft\MemberFigures;
use Modules\ActivityReport\Domain\Draft\MembershipBook;
use Modules\ActivityReport\Domain\Draft\People;
use Modules\ActivityReport\Domain\Draft\ReadActivity;
use Modules\ActivityReport\Domain\Draft\ReadingNotes;
use Modules\ActivityReport\Domain\Draft\SourceAnswer;
use Modules\ActivityReport\Domain\Draft\SourceOutcome;
use Modules\ActivityReport\Domain\Draft\WebReading;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use Throwable;

/**
 * Turns what the core's contracts answer into a draft. The ids of the accounts live only here and in
 * the objects of one call, to tell members from the rest and to count different people: nothing that
 * leaves it holds one.
 */
final readonly class DraftGenerator implements DraftGeneratorInterface
{
    public function __construct(
        private PeriodActivitiesInterface $activities,
        private EventParticipantsInterface $participants,
        private EventParticipantSourceRegistryInterface $participantSources,
        private AssociationMemberHistoryInterface $members,
        private PeriodTotalsInterface $totals,
        private TimezoneServiceInterface $timezones,
        private DraftComposer $composer,
        private ModuleManagerServiceInterface $modules,
        private ReportSettingsServiceInterface $settings,
    ) {}

    public function generate(ReportPeriod $period, EarlierDraft $earlier, DateTimeImmutable $now): GeneratedDraft
    {
        // Before anything else: without them nothing is asked
        $bands = $this->settings->current()->ageBands;
        $asked = new ActivityPeriod(
            $this->timezones->displayDayRange($period->startsOn->format('Y-m-d'))[0],
            $this->timezones->displayDayRange($period->endsOn->format('Y-m-d'))[1],
        );
        $answer = $this->activities->activities($asked);
        $web = $this->reading($answer, $asked, $now);
        $book = new MembershipBook;
        $membership = $this->askWhoWasAMember($web->started, $book);
        $totals = $this->totals->totals($asked);

        return new GeneratedDraft(
            period: $period,
            generatedAt: $now,
            // The players of a campaign in another period would be somebody else's
            draft: $this->composer->compose($web, $book, $earlier->activities, $earlier->period?->equals($period) === true ? $earlier->campaigns : [], $earlier->reviews, $earlier->counted),
            members: $this->memberFigures($period, $bands, $earlier),
            notes: new ReadingNotes(
                sources: $this->sources($answer, $earlier, $now),
                unavailableModules: $this->named($answer->unavailableModules),
                modulesUnreadable: $answer->modulesUnreadable,
                // One that does not run for a contract does not run for the other
                inactiveModules: $this->named(array_values(array_unique([...$answer->inactiveModules, ...$totals->inactiveModules]))),
                uninstalledModules: array_values(array_unique([...$answer->uninstalledModules, ...$totals->uninstalledModules])),
                membershipUnreadable: $membership['unreadable'],
                membershipApproximate: $membership['approximate'],
                membershipGaps: $membership['gaps'],
            ),
            internalLife: $this->internalLife($totals, $earlier, $earlier->period?->equals($period) === true, $now),
        );
    }

    /**
     * What each source gives is kept only when it is read. One that fails, or whose module could not be
     * asked, stays with what it gave for this same period, and one that nobody offers any more goes.
     */
    private function internalLife(PeriodTotalsResultDTO $answer, EarlierDraft $earlier, bool $isOfThisPeriod, DateTimeImmutable $now): InternalLife
    {
        $sources = [];
        foreach ($answer->sources as $source) {
            $sources[$source->type] = $source->isRead()
                ? $this->internalSource($source, $now)
                : InternalSource::unread($source->type, $source->label, $earlier->internalLife?->of($source->type), $isOfThisPeriod);
        }

        foreach ($earlier->internalLife->sources ?? [] as $before) {
            if (! isset($sources[$before->type]) && $answer->outcomeOf($before->type) === PeriodTotalsOutcome::Failed) {
                $sources[$before->type] = InternalSource::unread($before->type, $before->label, $before, $isOfThisPeriod);
            }
        }

        ksort($sources);

        return new InternalLife(array_values($sources), $this->named($answer->unavailableModules), $answer->modulesUnreadable);
    }

    private function internalSource(PeriodTotalsSourceResultDTO $source, DateTimeImmutable $now): InternalSource
    {
        return new InternalSource($source->type, $source->label, true, $now, array_map(
            static fn (PeriodTotalDTO $total): InternalTotal => new InternalTotal($total->key, $total->label, $total->count),
            $source->totals,
        ));
    }

    /**
     * By the name people read, as it is now: a report goes on saying the same when the module is gone. The
     * core is the site itself.
     *
     * @param  list<string>  $modules
     * @return list<string>
     */
    private function named(array $modules): array
    {
        return array_map(function (string $module): string {
            if ($module === 'core') {
                return (string) __('activity-report::messages.draft.notices.core');
            }

            try {
                return $this->modules->find(new ModuleName($module))?->displayName() ?? $module;
            } catch (Throwable) {
                return $module;
            }
        }, $modules);
    }

    private function reading(PeriodActivitiesResultDTO $answer, ActivityPeriod $period, DateTimeImmutable $now): WebReading
    {
        $read = array_filter($answer->sources, static fn (PeriodActivitySourceResultDTO $source): bool => $source->isRead());
        $started = [];
        $upcoming = [];
        $isAnyModuleOff = $answer->inactiveModules !== [] || $answer->uninstalledModules !== [];

        foreach ($read as $source) {
            foreach ($source->activities as $activity) {
                $facts = $this->facts($source->type, $activity);

                if ($activity->startsAt > $now) {
                    $upcoming[] = $facts;
                } else {
                    $started[] = $this->started($facts, $activity, $isAnyModuleOff);
                }
            }
        }

        return new WebReading(array_column($read, 'type'), $started, $upcoming, $period->start, $period->end, $this->participantModules());
    }

    /**
     * The modules that tell who took part in an event, by name: only which ones, never what they answer
     *
     * @return list<string>
     */
    private function participantModules(): array
    {
        $modules = array_values(array_unique(array_filter($this->participantSources->all())));
        sort($modules);

        return $modules;
    }

    private function facts(string $source, PeriodActivityDTO $activity): ActivityFacts
    {
        return new ActivityFacts(
            key: new ActivityKey($source, $activity->id),
            kind: $activity->kind,
            title: $activity->title,
            startsAt: $activity->startsAt,
            endsAt: $activity->endsAt,
            place: $activity->place,
            eventId: $activity->eventId,
            campaignId: $activity->campaign?->id,
            campaignTitle: $activity->campaign?->title,
            gameSystemId: $activity->gameSystem?->id,
            gameSystemName: $activity->gameSystem?->name,
            memberCents: $activity->price?->memberCents,
            nonMemberCents: $activity->price?->nonMemberCents,
            access: $activity->access,
        );
    }

    private function started(ActivityFacts $facts, PeriodActivityDTO $activity, bool $isAnyModuleOff): ReadActivity
    {
        $day = $this->timezones->toDisplay($activity->startsAt)->format('Y-m-d');
        $volunteers = $activity->volunteers instanceof ActivityPeopleDTO ? $this->people($activity->volunteers) : null;

        if ($activity->kind === PeriodActivityKind::Event && ! $activity->attendance->isKnown()) {
            return $this->event($facts, $day, $volunteers, $isAnyModuleOff);
        }

        return $activity->attendance->isKnown()
            ? ReadActivity::attendedBy($facts, $day, $activity->attendance->basis, $this->people($activity->attendance->people), $volunteers)
            : ReadActivity::withoutAttendance($facts, $day, AttendanceNotice::NotKnown, $volunteers);
    }

    /**
     * Who attended an event is another contract's answer, which joins its registrations and its games.
     * They are confirmed places, not arrivals. Nobody at all is no 0: most often the event took no
     * registrations on the web, and a module that does not run may have some.
     */
    private function event(ActivityFacts $facts, string $day, ?People $volunteers, bool $isAnyModuleOff): ReadActivity
    {
        $participants = $this->participants->participantsOf($facts->key->id);

        return match (true) {
            ! $participants->isRead() => ReadActivity::withoutAttendance($facts, $day, AttendanceNotice::Unreadable, $volunteers),
            $participants->totalCount() === 0 => ReadActivity::withoutAttendance($facts, $day, $isAnyModuleOff ? AttendanceNotice::NobodyFound : AttendanceNotice::NobodyRecorded, $volunteers),
            default => ReadActivity::attendedBy(
                $facts,
                $day,
                AttendanceBasis::ConfirmedRegistrations,
                new People($participants->userIds, count($participants->guests), $participants->unidentified),
                $volunteers,
            ),
        };
    }

    private function people(ActivityPeopleDTO $people): People
    {
        return new People($people->userIds, $people->guests, $people->unidentified);
    }

    /**
     * One question per day with activities, and per 500 accounts of that day. After a failure nobody
     * is asked again: whoever is left is unknown.
     *
     * @param  list<ReadActivity>  $activities
     * @return array{unreadable: bool, approximate: bool, gaps: list<MemberHistoryGap>}
     */
    private function askWhoWasAMember(array $activities, MembershipBook $book): array
    {
        $accountsByDay = [];
        foreach ($activities as $activity) {
            foreach ($activity->attendees->accounts ?? [] as $account) {
                $accountsByDay[$activity->day][$account] = $account;
            }
        }

        ksort($accountsByDay);
        $approximate = false;
        $gaps = [];

        try {
            foreach ($accountsByDay as $day => $accounts) {
                foreach (array_chunk(array_values($accounts), AssociationMemberHistoryInterface::MAX_ACCOUNTS) as $some) {
                    $answer = $this->members->membersOn(MembershipDay::fromString($day), $some);
                    $book->write($day, $answer->statuses);
                    $approximate = $approximate || $answer->approximate;

                    if ($answer->gap instanceof MemberHistoryGap) {
                        $gaps[$answer->gap->value] = $answer->gap;
                    }
                }
            }
        } catch (AssociationMemberHistoryUnavailableException) {
            // The core already logs why
            return ['unreadable' => true, 'approximate' => $approximate, 'gaps' => array_values($gaps)];
        }

        return ['unreadable' => false, 'approximate' => $approximate, 'gaps' => array_values($gaps)];
    }

    private function memberFigures(ReportPeriod $period, AgeBands $bands, EarlierDraft $earlier): MemberFigures
    {
        try {
            $movement = $this->members->movement(
                new MembershipPeriod(MembershipDay::of($period->startsOn), MembershipDay::of($period->endsOn)),
                $bands,
            );
        } catch (AssociationMemberHistoryUnavailableException) {
            // The figures of another period would be somebody else's
            return MemberFigures::unreadable($earlier->period?->equals($period) === true ? $earlier->members : null);
        }

        return $this->movement($movement);
    }

    private function movement(MemberMovementDTO $movement): MemberFigures
    {
        return new MemberFigures(
            opening: $movement->opening,
            joined: $movement->joined,
            left: $movement->left,
            closing: $movement->closing,
            closingDay: $movement->closingDay?->value,
            byAge: $movement->closingByAge?->rows(),
            withoutAge: $movement->closingByAge?->withoutBirthDate,
            source: $movement->source,
            approximate: $movement->approximate,
            gap: $movement->gap,
        );
    }

    /**
     * Every source that answered, failed, or once gave something to this report
     *
     * @return list<SourceAnswer>
     */
    private function sources(PeriodActivitiesResultDTO $answer, EarlierDraft $earlier, DateTimeImmutable $now): array
    {
        $before = [];
        foreach ($earlier->sources as $source) {
            $before[$source->type] = $source;
        }

        $sources = [];
        foreach ($answer->sources as $source) {
            $sources[$source->type] = new SourceAnswer(
                $source->type,
                // One that could not say its name is called by its type
                $source->label === $source->type ? $before[$source->type]->label ?? $source->label : $source->label,
                SourceOutcome::from($source->outcome->value),
                $source->isRead() ? $now : $before[$source->type]->readAt ?? null,
            );
        }

        foreach (array_diff_key($before, $sources) as $type => $source) {
            $sources[$type] = new SourceAnswer($type, $source->label, SourceOutcome::from($answer->outcomeOf($type)->value), $source->readAt);
        }

        ksort($sources);

        return array_values($sources);
    }
}
