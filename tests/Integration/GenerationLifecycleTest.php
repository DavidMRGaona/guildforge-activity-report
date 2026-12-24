<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Modules\ActivityReport\Application\DTOs\ActivityReportDataDTO;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Application\Services\DraftGeneratorInterface;
use Modules\ActivityReport\Application\Services\ReportGenerationServiceInterface;
use Modules\ActivityReport\Console\ReleaseAbandonedGenerationsCommand;
use Modules\ActivityReport\Domain\Draft\EarlierDraft;
use Modules\ActivityReport\Domain\Draft\GeneratedDraft;
use Modules\ActivityReport\Domain\Enums\GenerationProblem;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\GenerationFailedException;
use Modules\ActivityReport\Domain\Exceptions\GenerationUnavailableException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Domain\ValueObjects\Generation;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use Modules\ActivityReport\Infrastructure\Jobs\GenerateReportJob;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * A report is generated once per request, never stays «generating» for ever, and only the generation
 * it waits for writes on it
 */
final class GenerationLifecycleTest extends ModuleTestCase
{
    use CreatesActivityReports;
    use GeneratesReports;

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo($this->at('2026-06-15 10:00'));
        $this->fakeWeb();
        // The console was built before the module was enabled
        Artisan::registerCommand($this->app->make(ReleaseAbandonedGenerationsCommand::class));
    }

    public function test_asked_for_twice_it_is_generated_once(): void
    {
        Queue::fake();
        $report = $this->report('2026');

        $this->generations()->request($report->id);

        $this->assertSame(ReportStatus::Generating, $report->refresh()->status);

        try {
            $this->generations()->request($report->id);
            $this->fail('It was generated twice');
        } catch (ReportLockedException $refused) {
            $this->assertSame(ReportStatus::Generating, $refused->status);
        }

        Queue::assertPushed(GenerateReportJob::class, 1);
        Queue::assertPushed(static fn (GenerateReportJob $job): bool => $job->reportId === $report->id && $job->generationId === $report->generation_id && $job->afterCommit === true);
    }

    public function test_a_closed_report_is_not_generated(): void
    {
        $report = $this->report('2026', status: ReportStatus::Closed);

        $this->expectException(ReportLockedException::class);

        $this->generations()->request($report->id);
    }

    #[DataProvider('reportsThatNoLongerWait')]
    public function test_a_late_job_writes_nothing(?ReportStatus $status, ?string $generationId): void
    {
        Queue::fake();
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g')]);
        $report = $this->report('2026');
        $this->generations()->request($report->id);
        $late = (string) $report->refresh()->generation_id;

        if ($status instanceof ReportStatus) {
            $report->forceFill(['status' => $status, 'generation_id' => $generationId])->save();
        } else {
            $report->delete();
        }

        $this->generations()->run($report->id, $late);

        $this->assertSame([], $this->web->asked, 'The web is not even asked');
        $this->assertSame(0, $report->activities()->count());
        $this->assertFalse($this->generations()->giveUp($report->id, $late, GenerationProblem::Failed));

        if ($status instanceof ReportStatus) {
            $this->assertSame([$status, $generationId], [$report->refresh()->status, $report->generation_id]);
        }
    }

    /**
     * @return array<string, array{ReportStatus|null, string|null}>
     */
    public static function reportsThatNoLongerWait(): array
    {
        return [
            'waiting for a newer generation' => [ReportStatus::Generating, '019b0000-0000-7000-8000-000000000099'],
            'given up' => [ReportStatus::Draft, null],
            'closed' => [ReportStatus::Closed, null],
            'deleted' => [null, null],
        ];
    }

    #[DataProvider('changesWhileTheWebIsAsked')]
    public function test_what_changes_while_the_web_is_asked_is_seen_before_writing(string $change): void
    {
        Queue::fake();
        $report = $this->report('2026');
        $this->generations()->request($report->id);
        $generation = (string) $report->refresh()->generation_id;
        $this->whileAsking(static function () use ($report, $change): void {
            match ($change) {
                'newer' => $report->forceFill(['generation_id' => '019b0000-0000-7000-8000-000000000099'])->save(),
                'closed' => $report->forceFill(['status' => ReportStatus::Closed, 'generation_id' => null])->save(),
                'deleted' => $report->delete(),
                default => $report->forceFill(['ends_on' => '2026-06-30'])->save(),
            };
        });

        try {
            $this->generations()->run($report->id, $generation);
            $this->assertNotSame('period', $change, 'A changed period is tried again');
        } catch (GenerationFailedException) {
            $this->assertSame('period', $change);
        }

        $this->assertSame(0, DB::table('activity_report_drafts')->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function changesWhileTheWebIsAsked(): array
    {
        return ['another generation' => ['newer'], 'closed' => ['closed'], 'deleted' => ['deleted'], 'another period' => ['period']];
    }

    public function test_a_period_is_not_changed_nor_the_report_deleted_while_it_is_generated(): void
    {
        Queue::fake();
        $report = $this->report('2026');
        $this->generations()->request($report->id);
        $reports = $this->app->make(ActivityReportServiceInterface::class);

        foreach ([fn () => $reports->update($report->id, new ActivityReportDataDTO('2026', '2026-01-01', '2026-06-30')), fn () => $reports->delete($report->id)] as $change) {
            try {
                $change();
                $this->fail('It was changed');
            } catch (ReportLockedException $refused) {
                $this->assertSame(ReportStatus::Generating, $refused->status);
            }
        }
    }

    public function test_after_failing_for_good_it_is_a_draft_again_with_what_it_had(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$this->account()])]);
        $report = $this->generate($this->report('2026'));
        $generatedAt = $report->generated_at;
        $this->failGenerating('no way to read account 019b0000-0000-7000-8000-0000000000aa');
        config(['queue.default' => 'database']);

        $this->travel(1)->days();
        $this->generations()->request($report->id);
        $this->assertSame(ReportStatus::Generating, $report->refresh()->status);
        $failed = [];
        Event::listen(static function (JobFailed $event) use (&$failed): void {
            $failed[] = $event->exception;
        });

        foreach ([1, 2, 3] as $try) {
            $this->assertSame(ReportStatus::Generating, $report->refresh()->status, "Before try {$try}");
            $this->work();
            $this->travel(5)->minutes();
        }

        $this->assertSame(0, DB::table('jobs')->count());
        $report->refresh();
        $this->assertSame([ReportStatus::Draft, GenerationProblem::Failed, null], [$report->status, $report->generation_problem, $report->generation_id]);
        $this->assertTrue($generatedAt !== null && $report->generated_at?->equalTo($generatedAt));
        $this->assertSame(1, $report->activities()->count());

        // What is kept of the failure names nobody
        $this->assertCount(1, $failed);
        $this->assertStringNotContainsString('0000000000aa', (string) $failed[0]);
        $this->assertStringContainsString('RuntimeException', $failed[0]->getMessage());
    }

    public function test_the_queue_carries_the_ids_of_the_report_and_its_generation_and_nothing_else(): void
    {
        config(['queue.default' => 'database']);
        $account = $this->account();
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$account])]);
        $report = $this->report('2026');

        $this->generations()->request($report->id);

        $payload = (string) DB::table('jobs')->value('payload');
        $this->assertStringContainsString($report->id, $payload);
        $this->assertStringNotContainsString($account, $payload);
        $this->assertSame([], $this->web->asked, 'The job asks, not whoever pressed the button');

        $this->work();

        $this->assertSame([ReportStatus::Draft, 1], [$report->refresh()->status, $report->activities()->count()]);
    }

    public function test_when_it_cannot_be_queued_it_is_a_draft_again(): void
    {
        $bus = $this->createStub(Dispatcher::class);
        $bus->method('dispatch')->willThrowException(new RuntimeException('no queue'));
        $this->app->instance(Dispatcher::class, $bus);
        $report = $this->report('2026');

        try {
            $this->generations()->request($report->id);
            $this->fail('It was queued');
        } catch (GenerationUnavailableException $refused) {
            $this->assertFalse($refused->impersonating);
        }

        $this->assertSame([ReportStatus::Draft, GenerationProblem::NeverStarted], [$report->refresh()->status, $report->generation_problem]);
    }

    public function test_a_generation_nobody_took_waits_two_hours_and_gives_up(): void
    {
        Queue::fake();
        $report = $this->report('2026');
        $this->generations()->request($report->id);
        $late = (string) $report->refresh()->generation_id;

        $this->travel(119)->minutes();
        $this->assertSame(0, Artisan::call('activity-report:release-abandoned-generations'));
        $this->assertSame(ReportStatus::Generating, $report->refresh()->status);

        $this->travel(1)->minutes();
        $this->assertSame(0, Artisan::call('activity-report:release-abandoned-generations'));
        $this->assertGivenUp($report, GenerationProblem::NeverStarted);

        // Asked for again, the first job arrives and finds that it is not the one
        $this->generations()->request($report->id);
        $this->generations()->run($report->id, $late);
        $this->assertSame([ReportStatus::Generating, null], [$report->refresh()->status, $report->generation_problem]);
    }

    public function test_a_generation_whose_process_died_gives_up_half_an_hour_after_its_last_try(): void
    {
        Queue::fake();
        $report = $this->report('2026');
        $this->generations()->request($report->id);
        // It waited an hour for a worker, and that does not count
        $this->travel(60)->minutes();
        $report->refresh()->forceFill(['generation_started_at' => now()])->save();

        $this->travel(29)->minutes();
        $this->assertSame(0, $this->generations()->releaseAbandoned());

        $this->travel(1)->minutes();
        $this->assertSame(1, $this->generations()->releaseAbandoned());
        $this->assertSame([ReportStatus::Draft, GenerationProblem::Interrupted], [$report->refresh()->status, $report->generation_problem]);
        $this->assertSame(0, $this->generations()->releaseAbandoned());
    }

    /**
     * Nobody sweeps the lost ones when the scheduler does not run
     */
    public function test_one_that_will_never_end_gives_way_to_another(): void
    {
        Queue::fake();
        $report = $this->report('2026');
        $this->generations()->request($report->id);
        $lost = (string) $report->refresh()->generation_id;

        $this->travel(119)->minutes();

        try {
            $this->generations()->request($report->id);
            $this->fail('It may still end');
        } catch (ReportLockedException $refused) {
            $this->assertSame(ReportStatus::Generating, $refused->status);
        }

        $this->travel(1)->minutes();
        $this->generations()->request($report->id);

        $this->assertNotSame($lost, $report->refresh()->generation_id);
        $this->assertSame([ReportStatus::Generating, null, null], [$report->status, $report->generation_problem, $report->generation_started_at]);
        Queue::assertPushed(GenerateReportJob::class, 2);

        // The lost one arrives after all, and the new one is not asked for twice
        $this->generations()->run($report->id, $lost);
        $this->assertSame([], $this->web->asked);
        $this->expectException(ReportLockedException::class);
        $this->generations()->request($report->id);
    }

    public function test_one_that_cannot_be_released_does_not_cost_the_others(): void
    {
        Queue::fake();
        $log = Log::spy();
        $reports = [$this->report('2024', '2024-01-01', '2024-12-31'), $this->report('2025', '2025-01-01', '2025-12-31'), $this->report('2026')];
        foreach ($reports as $report) {
            $this->generations()->request($report->id);
        }
        $this->travel(3)->hours();
        $broken = $this->app->make(ActivityReportRepositoryInterface::class)->beingGenerated()[0];
        ActivityReportModel::saving(static function (ActivityReportModel $report) use ($broken): void {
            if ($report->id === $broken) {
                throw new RuntimeException('no way to write about somebody');
            }
        });

        $this->assertSame(2, $this->generations()->releaseAbandoned());

        $this->assertSame([$broken], ActivityReportModel::query()->where('status', ReportStatus::Generating)->pluck('id')->all());
        $log->shouldHaveReceived('error')->once()->with('An abandoned generation of an activity report could not be released.', ['report_id' => $broken, 'exception' => RuntimeException::class]);
    }

    /**
     * The web may take minutes to answer: holding the row meanwhile would keep everybody waiting
     */
    public function test_the_web_is_asked_outside_any_transaction(): void
    {
        Queue::fake();
        $report = $this->report('2026');
        $this->generations()->request($report->id);
        $outside = DB::transactionLevel();
        $levels = [];
        $this->whileAsking(static function () use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });

        $this->generations()->run($report->id, (string) $report->refresh()->generation_id);

        $this->assertSame([$outside], $levels);
    }

    /**
     * A try may take up to its timeout. The queue gives it to another worker after `retry_after`, and the
     * sweep gives up on it later than either, also counting the longest wait between two tries.
     */
    public function test_a_try_ends_before_anybody_takes_it_for_lost(): void
    {
        $job = new GenerateReportJob('report', 'generation');

        $this->assertTrue($job->failOnTimeout);

        foreach (['database', 'redis'] as $connection) {
            $retryAfter = config("queue.connections.{$connection}.retry_after");
            $this->assertIsInt($retryAfter);
            $this->assertLessThan($retryAfter, $job->timeout, $connection);
            $this->assertLessThan(Generation::MAX_RUN_MINUTES * 60, $retryAfter + max([0, ...$job->backoff()]), $connection);
        }
    }

    public function test_a_good_generation_forgets_the_problem_of_the_last_one(): void
    {
        $report = $this->report('2026');
        $report->forceFill(['generation_problem' => GenerationProblem::Failed])->save();

        $this->assertNull($this->generate($report)->generation_problem);
    }

    #[DataProvider('impersonations')]
    public function test_while_impersonating_nothing_is_generated(ImpersonationMode $mode): void
    {
        Queue::fake();
        $report = $this->report('2026');
        $this->app->make(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), UserModel::factory()->create(), $mode, 'log-id');

        try {
            $this->generations()->request($report->id);
            $this->fail('It was generated');
        } catch (GenerationUnavailableException $refused) {
            $this->assertTrue($refused->impersonating);
        }

        $this->assertSame(ReportStatus::Draft, $report->refresh()->status);
        Queue::assertNotPushed(GenerateReportJob::class);
    }

    /**
     * @return array<string, array{ImpersonationMode}>
     */
    public static function impersonations(): array
    {
        return ['only looking' => [ImpersonationMode::ReadOnly], 'simulating' => [ImpersonationMode::Simulate]];
    }

    public function test_the_sweep_is_scheduled(): void
    {
        Artisan::call('schedule:list');

        $this->assertStringContainsString('activity-report:release-abandoned-generations', Artisan::output());
    }

    private function assertGivenUp(ActivityReportModel $report, GenerationProblem $problem): void
    {
        $stored = ActivityReportModel::query()->findOrFail($report->id);
        $this->assertSame([ReportStatus::Draft, $problem, null], [$stored->status, $stored->generation_problem, $stored->generation_id]);
    }

    private function generations(): ReportGenerationServiceInterface
    {
        return $this->app->make(ReportGenerationServiceInterface::class);
    }

    private function work(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);
    }

    private function failGenerating(string $message): void
    {
        $this->whileAsking(static fn () => throw new RuntimeException($message));
    }

    /**
     * Something happens after the report began to be generated and before anything is written
     */
    private function whileAsking(callable $happens): void
    {
        $real = $this->app->make(DraftGeneratorInterface::class);
        $this->app->instance(DraftGeneratorInterface::class, new readonly class($real, $happens(...)) implements DraftGeneratorInterface
        {
            public function __construct(private DraftGeneratorInterface $real, private \Closure $happens) {}

            public function generate(ReportPeriod $period, EarlierDraft $earlier, DateTimeImmutable $now): GeneratedDraft
            {
                ($this->happens)();

                return $this->real->generate($period, $earlier, $now);
            }
        });
    }
}
