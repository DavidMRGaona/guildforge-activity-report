<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use Closure;
use Modules\ActivityReport\Domain\Closing\ClosingProspect;
use Modules\ActivityReport\Domain\Draft\InternalLife;
use Modules\ActivityReport\Domain\Draft\SourceOutcome;
use Modules\ActivityReport\Domain\Enums\GenerationProblem;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportDraftModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

/**
 * What the board should know before closing a report: none of it stops it, and all of it would stay as it
 * is. What closing deletes is told apart (ClosingActions). Each in one line, with the names of what it is about.
 */
final readonly class ClosingNotices
{
    private function __construct(
        private ActivityReportModel $report,
        private ActivityReportDraftModel $draft,
        private ClosingProspect $prospect,
    ) {}

    /**
     * @return list<string>
     */
    public static function of(ActivityReportModel $report, ClosingProspect $prospect): array
    {
        $draft = $report->draft()->first();

        return $draft instanceof ActivityReportDraftModel ? new self($report, $draft, $prospect)->all() : [];
    }

    /**
     * @return list<string>
     */
    private function all(): array
    {
        $problem = $this->report->problem();
        $life = $this->draft->internalLife();
        $failed = array_unique([
            ...array_column(array_filter($this->draft->sources, static fn (array $source): bool => SourceOutcome::from($source['outcome']) !== SourceOutcome::Read), 'label'),
            ...array_column($life?->unread() ?? [], 'label'),
        ]);
        $wereModulesMissing = $this->draft->modules_unreadable || $this->draft->unavailable_modules !== []
            || $life?->modulesUnreadable === true || ($life->unavailableModules ?? []) !== [];

        return array_values(array_filter([
            $problem instanceof GenerationProblem ? $this->say('failed') : null,
            $this->prospect->isOver ? null : $this->say('not_over', ['day' => DraftTexts::day($this->report->ends_on), 'generated' => DraftTexts::moment($this->prospect->generatedAt)]),
            $this->draft->upcoming > 0 ? DraftTexts::choice('closing.notices.upcoming', $this->draft->upcoming) : null,
            $this->naming('escaped', static fn (ReviewedActivity $activity): bool => $activity->web->hasEscaped),
            $this->naming('unused_input', static fn (ReviewedActivity $activity): bool => $activity->hasUnusedInput() && ! $activity->goesOnClosing()),
            $this->naming('without_attendance', static fn (ReviewedActivity $activity): bool => $activity->isOnItsOwn() && $activity->editions !== [] && ! $activity->attendance->isKnown()),
            $failed === [] ? null : $this->say('sources', ['sources' => implode(', ', $failed)]),
            $wereModulesMissing ? $this->say('modules') : null,
            $this->draft->membership_unreadable || $this->draft->members_unreadable ? $this->say('membership') : null,
            $life instanceof InternalLife ? null : $this->say('no_internal_life'),
        ]));
    }

    /**
     * @param  Closure(ReviewedActivity): bool  $isAbout
     */
    private function naming(string $key, Closure $isAbout): ?string
    {
        $titles = array_map(fn (string $id): string => (string) $this->prospect->reviewed->activity($id)?->facts->title, $this->prospect->reviewed->idsWhere($isAbout));

        return $titles === [] ? null : DraftTexts::choice('closing.notices.'.$key, count($titles), ['activities' => DraftTexts::names($titles)]);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function say(string $key, array $replace = []): string
    {
        return DraftTexts::text('closing.notices.'.$key, $replace);
    }
}
