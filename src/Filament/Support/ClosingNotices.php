<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use App\Application\Services\TimezoneServiceInterface;
use Closure;
use Modules\ActivityReport\Domain\Draft\SourceOutcome;
use Modules\ActivityReport\Domain\Enums\GenerationProblem;
use Modules\ActivityReport\Domain\Review\ReviewedActivity;
use Modules\ActivityReport\Domain\Review\ReviewedReport;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportDraftModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

/**
 * What the board should know before closing a report: none of it stops it, and all of it would stay as it
 * is. Each in one line, with the names of what it is about.
 */
final readonly class ClosingNotices
{
    private function __construct(
        private ActivityReportModel $report,
        private ActivityReportDraftModel $draft,
        private ReviewedReport $reviewed,
    ) {}

    /**
     * @return list<string>
     */
    public static function of(ActivityReportModel $report, ReviewedReport $reviewed): array
    {
        $draft = $report->draft()->first();

        return $draft instanceof ActivityReportDraftModel ? new self($report, $draft, $reviewed)->all() : [];
    }

    /**
     * @return list<string>
     */
    private function all(): array
    {
        $problem = $this->report->problem();
        $lastDay = $this->report->ends_on->format('Y-m-d');
        $failed = array_column(array_filter($this->draft->sources, static fn (array $source): bool => SourceOutcome::from($source['outcome']) !== SourceOutcome::Read), 'label');

        return array_values(array_filter([
            $problem instanceof GenerationProblem ? $this->say('failed') : null,
            $lastDay >= resolve(TimezoneServiceInterface::class)->today()->format('Y-m-d') ? $this->say('not_over', ['day' => DraftTexts::day($this->report->ends_on)]) : null,
            $this->draft->upcoming > 0 ? DraftTexts::choice('closing.notices.upcoming', $this->draft->upcoming) : null,
            $this->naming('escaped', static fn (ReviewedActivity $activity): bool => $activity->web->hasEscaped),
            $this->naming('unused_input', static fn (ReviewedActivity $activity): bool => $activity->hasUnusedInput()),
            $this->naming('without_attendance', static fn (ReviewedActivity $activity): bool => $activity->isOnItsOwn() && $activity->editions !== [] && ! $activity->attendance->isKnown()),
            $failed === [] ? null : $this->say('sources', ['sources' => implode(', ', $failed)]),
            $this->draft->modules_unreadable || $this->draft->unavailable_modules !== [] ? $this->say('modules') : null,
            $this->draft->membership_unreadable || $this->draft->members_unreadable ? $this->say('membership') : null,
        ]));
    }

    /**
     * @param  Closure(ReviewedActivity): bool  $isAbout
     */
    private function naming(string $key, Closure $isAbout): ?string
    {
        $titles = array_map(fn (string $id): string => (string) $this->reviewed->activity($id)?->facts->title, $this->reviewed->idsWhere($isAbout));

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
