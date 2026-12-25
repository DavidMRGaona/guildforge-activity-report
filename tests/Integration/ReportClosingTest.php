<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use App\Domain\PeriodActivities\PeriodActivityKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\ActivityReport\Application\DTOs\ActivityByHandDTO;
use Modules\ActivityReport\Application\DTOs\ActivityReportDataDTO;
use Modules\ActivityReport\Application\DTOs\ActivityReviewDTO;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Application\Services\ActivityReviewServiceInterface;
use Modules\ActivityReport\Application\Services\ReportClosingServiceInterface;
use Modules\ActivityReport\Application\Services\ReportGenerationServiceInterface;
use Modules\ActivityReport\Application\Services\ReportTextsServiceInterface;
use Modules\ActivityReport\Domain\Closing\ClosingBlocker;
use Modules\ActivityReport\Domain\Enums\GenerationProblem;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\ReportChangedException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Exceptions\ReportNotClosedException;
use Modules\ActivityReport\Domain\Exceptions\ReportNotReadyException;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use Modules\ActivityReport\Infrastructure\Jobs\GenerateReportJob;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\AssertsRefusals;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use Tests\Support\Modules\ModuleTestCase;

/**
 * A closed report changes in nothing until it is reopened
 */
final class ReportClosingTest extends ModuleTestCase
{
    use AssertsRefusals;
    use CreatesActivityReports;
    use GeneratesReports;

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo($this->at('2026-06-15 10:00'));
        $this->fakeWeb();
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$this->account()])]);
    }

    public function test_it_is_closed_and_reopened(): void
    {
        $report = $this->generate($this->report('2026'));
        $this->assertNull($this->closing()->prospect($report->id)->blocker);

        $this->close($report);
        $this->assertSame(ReportStatus::Closed, $report->refresh()->status);
        $this->assertTrue($report->closed_at?->equalTo($this->at('2026-06-15 10:00')));

        $this->closing()->reopen($report->id);
        $reopened = ActivityReportModel::query()->sole();
        $this->assertSame([ReportStatus::Draft, null], [$reopened->status, $reopened->closed_at]);
        $this->review()->hide($report->id, $this->stored($report, 'g')->id, $this->versionOf($report));
    }

    public function test_nothing_of_a_closed_report_is_written(): void
    {
        $report = $this->generate($this->report('2026'));
        $byHand = $this->review()->addByHand($report->id, $this->talk());
        $report = $this->generate($report);
        $game = $this->stored($report, 'g')->id;
        [$version, $ofHand] = [$this->versionOf($report), (string) $this->review()->report($report->id)->version($byHand)];
        $this->texts()->save($report->id, 0, new BoardTexts('Introducción'));
        $this->close($report);
        $before = $this->everything();

        foreach ([
            fn () => $this->app->make(ReportGenerationServiceInterface::class)->request($report->id),
            fn () => $this->app->make(ActivityReportServiceInterface::class)->update($report->id, new ActivityReportDataDTO('Otro', '2026-01-01', '2026-12-31')),
            fn () => $this->review()->correct($report->id, $game, $version, new ActivityReviewDTO(new Corrections('Otra'))),
            fn () => $this->review()->hide($report->id, $game, $version),
            fn () => $this->review()->keep($report->id, $game, $version),
            fn () => $this->review()->addByHand($report->id, $this->talk()),
            fn () => $this->review()->changeByHand($report->id, $byHand, $ofHand, $this->talk()),
            fn () => $this->review()->deleteByHand($report->id, $byHand, $ofHand),
            fn () => $this->texts()->save($report->id, 1, new BoardTexts('Otra')),
            fn () => $this->closing()->close($report->id, $this->closing()->prospect($report->id)->version),
        ] as $write) {
            $this->assertSame(ReportStatus::Closed, $this->assertRefused(ReportLockedException::class, $write)->status);
        }

        // Nor by what runs on its own
        $this->travel(5)->hours();
        $this->app->make(ReportGenerationServiceInterface::class)->releaseAbandoned();
        $this->assertSame($before, $this->everything());
    }

    /**
     * It gave up, the report was closed, and the job that was late gets to run then
     */
    public function test_a_late_job_writes_nothing_on_a_closed_report(): void
    {
        $report = $this->generate($this->report('2026'));
        Queue::fake();
        $this->app->make(ReportGenerationServiceInterface::class)->request($report->id);
        $job = Queue::pushed(GenerateReportJob::class)->sole();
        $this->assertInstanceOf(GenerateReportJob::class, $job);
        $this->assertRefused(ReportLockedException::class, fn () => $this->close($report));

        $this->travel(3)->hours();
        $this->app->make(ReportGenerationServiceInterface::class)->releaseAbandoned();
        $this->close($report);
        $this->web->read('game-tables.table', 'Partidas', []);
        $before = $this->everything();

        $job->handle($this->app->make(ReportGenerationServiceInterface::class));
        $this->assertSame($before, $this->everything());
    }

    /**
     * What a closed report says would be less than what was, or of other days
     */
    public function test_one_that_has_to_be_generated_again_is_not_closed(): void
    {
        $report = $this->report('2026');
        $this->assertBlockedBy(ClosingBlocker::NeverGenerated, $report);

        $report = $this->generate($report);
        $this->review()->hide($report->id, $this->stored($report, 'g')->id, $this->versionOf($report));
        $this->assertBlockedBy(ClosingBlocker::Outdated, $report);

        $report = $this->generate($report);
        $this->app->make(ActivityReportServiceInterface::class)->update($report->id, new ActivityReportDataDTO('2026', '2026-01-01', '2026-11-30'));
        $this->assertBlockedBy(ClosingBlocker::PeriodChanged, $report);

        $report = $this->generate($report);
        $this->close($report);
        $this->assertSame(ReportStatus::Closed, $report->refresh()->status);
    }

    /**
     * Generated on the first of December and closed in February, all of December would be missing
     */
    public function test_one_generated_before_its_period_ended_is_not_closed_once_it_has(): void
    {
        // In the zone people see the year ends an hour before it does in UTC
        $this->travelTo($this->at('2026-12-31 23:59'));
        $report = $this->generate($this->report('2026'));
        $prospect = $this->closing()->prospect($report->id);
        $this->assertSame([null, false], [$prospect->blocker, $prospect->isOver]);

        $this->travelTo($this->at('2027-01-01 00:00'));
        $this->assertTrue($this->closing()->prospect($report->id)->isOver);
        $this->assertBlockedBy(ClosingBlocker::GeneratedBeforeTheEnd, $report);

        $report = $this->generate($report);
        $this->assertNull($this->closing()->prospect($report->id)->blocker);
        $this->close($report);
        $this->assertSame(ReportStatus::Closed, $report->refresh()->status);
    }

    /**
     * With no activity to tell one version from another
     */
    public function test_a_generation_that_brought_nothing_is_another_version_too(): void
    {
        $this->web->read('game-tables.table', 'Partidas', []);
        $report = $this->generate($this->report('2026'));
        $seen = $this->closing()->prospect($report->id)->version;

        $this->travel(1)->minutes();
        $this->generate($report);
        $this->assertRefused(ReportChangedException::class, fn () => $this->closing()->close($report->id, $seen));
    }

    /**
     * Only the edition for members changed
     */
    public function test_either_edition_out_of_date_is_enough(): void
    {
        $report = $this->generate($this->report('2026'));
        $this->review()->correct($report->id, $this->stored($report, 'g')->id, $this->versionOf($report), new ActivityReviewDTO(new Corrections, inExternal: false));
        $report = $this->generate($report);
        $this->review()->hide($report->id, $this->stored($report, 'g')->id, $this->versionOf($report));

        $this->assertBlockedBy(ClosingBlocker::Outdated, $report);
    }

    /**
     * Whoever closes it froze what they had in front, and nothing else
     */
    public function test_what_changed_since_it_was_looked_at_is_not_closed(): void
    {
        $report = $this->generate($this->report('2026'));
        $id = $this->review()->addByHand($report->id, $this->talk());
        $report = $this->generate($report);

        foreach ([
            'a text' => fn () => $this->texts()->save($report->id, 0, new BoardTexts('Nueva')),
            'a title' => fn () => $this->review()->correct($report->id, $this->stored($report, 'g')->id, $this->versionOf($report), new ActivityReviewDTO(new Corrections('Otra'))),
            'the year' => fn () => $this->app->make(ActivityReportServiceInterface::class)->update($report->id, new ActivityReportDataDTO('Curso 2026', '2026-01-01', '2026-12-31')),
            'a generation' => function () use ($report): void {
                $this->travel(1)->minutes();
                $this->generate($report);
            },
            'a deletion' => fn () => $this->review()->deleteByHand($report->id, $id, (string) $this->review()->report($report->id)->version($id)),
        ] as $what => $change) {
            $seen = $this->closing()->prospect($report->id)->version;
            $this->assertSame($seen, $this->closing()->prospect($report->id)->version);
            $change();
            $this->assertRefused(ReportChangedException::class, fn () => $this->closing()->close($report->id, $seen));
            $this->assertSame(ReportStatus::Draft, $report->refresh()->status, $what);
        }
    }

    public function test_only_a_closed_one_is_reopened(): void
    {
        $report = $this->report('2026');
        $this->assertRefused(ReportNotClosedException::class, fn () => $this->closing()->reopen($report->id));
        $this->assertRefused(ActivityReportNotFoundException::class, fn () => $this->closing()->reopen('019b0000-0000-7000-8000-0000000000ff'));
        $this->assertRefused(ActivityReportNotFoundException::class, fn () => $this->closing()->close('019b0000-0000-7000-8000-0000000000ff', ''));
        $this->assertRefused(ActivityReportNotFoundException::class, fn () => $this->closing()->prospect('019b0000-0000-7000-8000-0000000000ff'));
    }

    /**
     * It failed, and the board closes it with what it had: reopened, it is as it was
     */
    public function test_a_generation_that_went_wrong_is_still_known_once_reopened(): void
    {
        $report = $this->generate($this->report('2026'));
        $report->forceFill(['generation_problem' => GenerationProblem::Failed])->save();
        $this->close($report);

        $this->closing()->reopen($report->id);
        $this->assertSame(GenerationProblem::Failed, $report->refresh()->generation_problem);
    }

    private function assertBlockedBy(ClosingBlocker $blocker, ActivityReportModel $report): void
    {
        $prospect = $this->closing()->prospect($report->id);
        $this->assertSame($blocker, $prospect->blocker);
        $this->assertSame($blocker, $this->assertRefused(ReportNotReadyException::class, fn () => $this->closing()->close($report->id, $prospect->version))->blocker);
        $this->assertSame(ReportStatus::Draft, $report->refresh()->status);
    }

    private function close(ActivityReportModel $report): void
    {
        $this->closing()->close($report->id, $this->closing()->prospect($report->id)->version);
    }

    private function talk(): ActivityByHandDTO
    {
        return new ActivityByHandDTO(PeriodActivityKind::Event, $this->at('2026-03-20 18:00'), null, new ActivityReviewDTO(new Corrections('Mesa redonda')));
    }

    private function versionOf(ActivityReportModel $report): string
    {
        return (string) $this->review()->report($report->id)->version($this->stored($report, 'g')->id);
    }

    /**
     * @return list<string>
     */
    private function everything(): array
    {
        return array_map(static fn (string $table): string => DB::table($table)->get()->toJson(), [
            'activity_report_reports', 'activity_report_activities', 'activity_report_reviews', 'activity_report_drafts', 'activity_report_campaigns', 'activity_report_texts',
        ]);
    }

    private function closing(): ReportClosingServiceInterface
    {
        return $this->app->make(ReportClosingServiceInterface::class);
    }

    private function review(): ActivityReviewServiceInterface
    {
        return $this->app->make(ActivityReviewServiceInterface::class);
    }

    private function texts(): ReportTextsServiceInterface
    {
        return $this->app->make(ReportTextsServiceInterface::class);
    }
}
