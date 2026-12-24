<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use DateTimeImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Modules\ActivityReport\Application\Services\DraftGeneratorInterface;
use Modules\ActivityReport\Domain\Draft\ActivityState;
use Modules\ActivityReport\Domain\Draft\Draft;
use Modules\ActivityReport\Domain\Draft\DraftComposer;
use Modules\ActivityReport\Domain\Draft\EarlierDraft;
use Modules\ActivityReport\Domain\Draft\GeneratedDraft;
use Modules\ActivityReport\Domain\Draft\MemberFigures;
use Modules\ActivityReport\Domain\Draft\MembershipBook;
use Modules\ActivityReport\Domain\Draft\People;
use Modules\ActivityReport\Domain\Draft\ReadingNotes;
use Modules\ActivityReport\Domain\Draft\WebReading;
use Modules\ActivityReport\Domain\Enums\GenerationProblem;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\GenerationFailedException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\DraftRepositoryInterface;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use Modules\ActivityReport\Infrastructure\Jobs\GenerateReportJob;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories\EloquentActivityReportRepository;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories\EloquentDraftRepository;
use Modules\ActivityReport\Infrastructure\Services\ReportGenerationService;
use Modules\ActivityReport\Tests\Support\BuildsWebActivities;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\RacesOnTwoConnections;
use Tests\TestCase;

/**
 * Two people pressing «Generar» at once, or two workers finishing the same generation at once
 */
final class GenerationRaceTest extends TestCase
{
    use BuildsWebActivities;
    use CreatesActivityReports;
    use RacesOnTwoConnections;

    /** @var list<GenerateReportJob> */
    private array $queued = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(ActivityReportRepositoryInterface::class, EloquentActivityReportRepository::class);
        $this->app->bind(DraftRepositoryInterface::class, EloquentDraftRepository::class);
        $this->app->instance(DraftGeneratorInterface::class, $this->oneGame());
        $bus = $this->createStub(Dispatcher::class);
        $bus->method('dispatch')->willReturnCallback(function (object $job): void {
            $this->assertInstanceOf(GenerateReportJob::class, $job);
            $this->queued[] = $job;
        });
        $this->app->instance(Dispatcher::class, $bus);
        $this->setUpRace();
    }

    protected function tearDown(): void
    {
        $this->tearDownRace();

        parent::tearDown();
    }

    public function test_two_people_asking_at_once_generate_it_once(): void
    {
        $id = $this->report('2026')->id;
        $ask = fn () => $this->app->make(ReportGenerationService::class)->request($id);

        $this->secondWaitsForFirst($ask, $ask);

        try {
            $ask();
            $this->fail('It was generated twice');
        } catch (ReportLockedException $refused) {
            $this->assertSame(ReportStatus::Generating, $refused->status);
        }

        $this->assertCount(1, $this->queued);
        $this->assertSame($this->queued[0]->generationId, ActivityReportModel::query()->sole()->generation_id);
    }

    public function test_two_workers_with_the_same_job_write_once(): void
    {
        $id = $this->report('2026')->id;
        $this->app->make(ReportGenerationService::class)->request($id);
        $job = $this->queued[0];
        $run = fn () => $this->app->make(ReportGenerationService::class)->run($id, $job->generationId);

        DB::connection(self::FIRST)->beginTransaction();
        $run();
        DB::setDefaultConnection(self::SECOND);
        DB::statement("SET lock_timeout = '300ms'");

        try {
            $run();
            $this->fail('The second worker did not wait for the first');
        } catch (GenerationFailedException) {
            // Its lock timeout, which says neither the query nor its values
        }

        DB::connection(self::FIRST)->commit();
        $generatedAt = ActivityReportModel::query()->sole()->generated_at;
        $run();
        $this->app->make(ReportGenerationService::class)->giveUp($id, $job->generationId, GenerationProblem::Failed);

        $report = ActivityReportModel::query()->sole();
        $this->assertSame([ReportStatus::Draft, null], [$report->status, $report->generation_problem]);
        $this->assertEquals($generatedAt, $report->generated_at);
        $this->assertSame([ActivityState::Current], ActivityReportActivityModel::query()->pluck('state')->all());
    }

    private function oneGame(): DraftGeneratorInterface
    {
        $reading = new WebReading([self::GAMES], [$this->game('g', new People(['a']))], [], new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2027-01-01'));

        return new readonly class($reading) implements DraftGeneratorInterface
        {
            public function __construct(private WebReading $reading) {}

            public function generate(ReportPeriod $period, EarlierDraft $earlier, DateTimeImmutable $now): GeneratedDraft
            {
                return new GeneratedDraft($period, $now, $this->draft($earlier), new MemberFigures, new ReadingNotes);
            }

            private function draft(EarlierDraft $earlier): Draft
            {
                return new DraftComposer()->compose($this->reading, new MembershipBook, $earlier->activities, $earlier->campaigns);
            }
        };
    }
}
