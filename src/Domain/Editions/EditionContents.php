<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Editions;

use App\Domain\PeriodActivities\PeriodActivityKind;
use DateTimeImmutable;
use DateTimeZone;
use Modules\ActivityReport\Domain\Draft\InternalLife;
use Modules\ActivityReport\Domain\Draft\MemberFigures;
use Modules\ActivityReport\Domain\Draft\ReadingNotes;
use Modules\ActivityReport\Domain\Draft\SourceAnswer;
use Modules\ActivityReport\Domain\Draft\SourceOutcome;
use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Review\EditionTotals;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Domain\Review\ReviewedReport;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use Modules\ActivityReport\Domain\Texts\Signature;
use Modules\ActivityReport\Domain\Texts\TextSection;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;

/**
 * Everything an edition of a report says, and the only place that decides it: whatever is printed or
 * downloaded is drawn from here, so what is hidden, internal or of the other edition is never at hand to
 * be shown by mistake. The figures are added up by ReviewedDraft.
 *
 * What only the members are told goes in a part of its own that is null in the external edition.
 */
final readonly class EditionContents
{
    /**
     * @param  DateTimeImmutable|null  $until  when it was generated, if its period was not over: it goes no further
     * @param  list<TextSection>  $sections
     * @param  MemberMovement|null  $movement  only for the members
     * @param  list<PublishedActivity>  $events
     * @param  list<PublishedActivity>  $tournaments
     * @param  list<PublishedCampaign>  $campaigns
     * @param  list<PublishedActivity>  $sessionsWithoutCampaign
     * @param  PublishedInternalLife|null  $internalLife  only for the members
     * @param  list<PublishedActivity>  $every
     */
    private function __construct(
        public Edition $edition,
        public string $year,
        public ReportPeriod $period,
        public bool $isFinal,
        public ?DateTimeImmutable $until,
        public ?string $introduction,
        public array $sections,
        public Signature $signature,
        public EditionTotals $totals,
        public MembersAtClosing $members,
        public ?MemberMovement $movement,
        public array $events,
        public array $tournaments,
        public array $campaigns,
        public array $sessionsWithoutCampaign,
        public LooseGames $games,
        public ?PublishedInternalLife $internalLife,
        private array $every,
        private bool $areMembersApproximate,
        private bool $isMembershipApproximate,
        private bool $mayBeIncomplete,
    ) {}

    /**
     * @param  InternalLife|null  $internalLife  null when it was generated before there was any
     * @param  DateTimeImmutable  $end  the first instant after the period, where people see it
     * @param  DateTimeZone  $zone  where people see the dates
     */
    public static function of(
        ActivityReport $report,
        ReviewedReport $reviewed,
        BoardTexts $texts,
        MemberFigures $members,
        ReadingNotes $notes,
        ?InternalLife $internalLife,
        Edition $edition,
        DateTimeImmutable $end,
        DateTimeZone $zone,
    ): self {
        $draft = $reviewed->draft;
        $publish = static function (array $activities) use ($edition, $draft): array {
            usort($activities, static fn (ReviewedActivity $a, ReviewedActivity $b): int => $a->facts->startsAt <=> $b->facts->startsAt);

            return array_map(static fn (ReviewedActivity $activity): PublishedActivity => PublishedActivity::of($activity, $edition, $draft), $activities);
        };
        $shown = array_values(array_filter($draft->activities, static fn (ReviewedActivity $activity): bool => $activity->isShownIn($edition)));
        $sessions = $draft->sessions($edition);

        $campaigns = [];
        foreach ($reviewed->campaigns($edition) as $campaign) {
            $campaigns[] = PublishedCampaign::of($campaign, $sessions[$campaign->source.' '.$campaign->campaignId] ?? []);
        }

        return new self(
            edition: $edition,
            year: $report->fiscalYear->value,
            period: $report->period,
            isFinal: $report->status === ReportStatus::Closed,
            until: $reviewed->generatedAt < $end ? $reviewed->generatedAt : null,
            introduction: $texts->introduction,
            sections: $texts->sectionsIn($edition),
            signature: $texts->signature,
            totals: $reviewed->totals($edition),
            members: MembersAtClosing::of($members, $report->period->endsOn),
            movement: $edition === Edition::Members ? MemberMovement::of($members) : null,
            events: $publish($draft->onTheirOwn($edition, PeriodActivityKind::Event)),
            tournaments: $publish($draft->onTheirOwn($edition, PeriodActivityKind::Tournament)),
            campaigns: $campaigns,
            sessionsWithoutCampaign: $publish(array_values(array_filter(
                $draft->onTheirOwn($edition, PeriodActivityKind::CampaignSession),
                static fn (ReviewedActivity $session): bool => $session->facts->campaignId === null,
            ))),
            games: LooseGames::of(
                $draft->onTheirOwn($edition, PeriodActivityKind::GameSession),
                $draft->sum($edition, PeriodActivityKind::GameSession),
                $zone,
            ),
            internalLife: $edition === Edition::Members ? PublishedInternalLife::of($internalLife, $end) : null,
            // An event told as its tournament is already there
            every: $publish(array_values(array_filter($shown, static fn (ReviewedActivity $activity): bool => ! $activity->isToldAsItsTournament()))),
            areMembersApproximate: $members->approximate && $members->closing !== null,
            isMembershipApproximate: $notes->membershipApproximate,
            mayBeIncomplete: $notes->modulesUnreadable
                || $notes->unavailableModules !== []
                || array_any($notes->sources, static fn (SourceAnswer $source): bool => $source->outcome !== SourceOutcome::Read),
        );
    }

    /**
     * Every activity of the edition, one by one, from the first to the last. The ones within another
     * (`isWithin`) are not added up apart, and are left out unless they are asked for.
     *
     * @return list<PublishedActivity>
     */
    public function activities(bool $withTheOnesWithin = true): array
    {
        return $withTheOnesWithin
            ? $this->every
            : array_values(array_filter($this->every, static fn (PublishedActivity $activity): bool => ! $activity->isWithin));
    }

    /**
     * What has to be said under the figures, only when there is something to say it of: the activities whose
     * figures are there, each or added up with others, and the campaigns
     *
     * @param  bool  $withEveryActivity  whether they are listed one by one, also the ones within another
     * @return list<EditionNote>
     */
    public function notes(bool $withEveryActivity = false): array
    {
        $activities = $this->activities($withEveryActivity);

        return array_values(array_filter(EditionNote::cases(), fn (EditionNote $note): bool => match ($note) {
            EditionNote::Registrations => array_any($activities, static fn (PublishedActivity $activity): bool => $activity->howCounted === HowCounted::Registered)
                || array_any($this->campaigns, static fn (PublishedCampaign $campaign): bool => $campaign->hasRegistrations),
            EditionNote::NoData => array_any($activities, static fn (PublishedActivity $activity): bool => (int) $activity->noData > 0)
                || array_any($this->campaigns, static fn (PublishedCampaign $campaign): bool => (int) $campaign->noData > 0),
            EditionNote::AtLeast => (int) $this->totals->people > 0 || (int) $this->totals->volunteers > 0,
            EditionNote::Approximate => $this->areMembersApproximate
                || array_any($activities, $this->isSplitApproximate(...))
                || ($this->isMembershipApproximate && array_any($this->campaigns, static fn (PublishedCampaign $campaign): bool => (int) $campaign->members + (int) $campaign->nonMembers > 0)),
            EditionNote::MayBeIncomplete => $this->mayBeIncomplete,
        }));
    }

    /**
     * Whether who was a member at an activity comes from an approximate history. What the board tells apart
     * no longer does.
     */
    public function isSplitApproximate(PublishedActivity $activity): bool
    {
        return $this->isMembershipApproximate
            && $activity->howCounted !== HowCounted::ByTheBoard
            && (int) $activity->members + (int) $activity->nonMembers > 0;
    }
}
