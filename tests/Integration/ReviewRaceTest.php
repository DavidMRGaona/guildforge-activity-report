<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PeriodActivities\PeriodActivityKind;
use DateTimeImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Modules\ActivityReport\Application\DTOs\ActivityByHandDTO;
use Modules\ActivityReport\Application\DTOs\ActivityReviewDTO;
use Modules\ActivityReport\Application\Services\DraftGeneratorInterface;
use Modules\ActivityReport\Domain\Draft\ReportActivity;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\ActivityChangedException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\DraftRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\ReviewRepositoryInterface;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportReviewModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories\EloquentActivityReportRepository;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories\EloquentDraftRepository;
use Modules\ActivityReport\Infrastructure\Services\ActivityReviewService;
use Modules\ActivityReport\Infrastructure\Services\ReportGenerationService;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\RacesOnTwoConnections;
use Tests\TestCase;

/**
 * Two people of the board on the same activity at once, and one who corrects while another generates
 */
final class ReviewRaceTest extends TestCase
{
    use CreatesActivityReports;
    use RacesOnTwoConnections;

    /** The row of the report, read to hold it before anything is read of its activities */
    private const string LOCKED_READ = '/^select .* from "activity_report_reports" .* for update$/';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(ActivityReportRepositoryInterface::class, EloquentActivityReportRepository::class);
        $this->app->bind(DraftRepositoryInterface::class, EloquentDraftRepository::class);
        $this->app->bind(ReviewRepositoryInterface::class, EloquentDraftRepository::class);
        $this->app->instance(DraftGeneratorInterface::class, $this->createStub(DraftGeneratorInterface::class));
        $this->app->instance(Dispatcher::class, $this->createStub(Dispatcher::class));
        // Read from its settings otherwise, which live in the other schema
        $timezones = $this->createStub(TimezoneServiceInterface::class);
        $timezones->method('toDisplay')->willReturnArgument(0);
        $this->app->instance(TimezoneServiceInterface::class, $timezones);
        $this->setUpRace();
    }

    protected function tearDown(): void
    {
        $this->tearDownRace();

        parent::tearDown();
    }

    public function test_two_people_correcting_at_once_write_one(): void
    {
        [$report, $activity, $version] = $this->activityByHand();
        $write = fn (string $title): \Closure => fn () => $this->service()->changeByHand($report, $activity, $version, $this->byHand($title));

        $this->secondWaitsForFirst($write('De la primera'), $write('De la segunda'), self::LOCKED_READ);

        $this->assertRefusedAs(ActivityChangedException::class, $write('De la segunda'));
        $this->assertSame(['De la primera', 2], [ActivityReportActivityModel::query()->sole()->title, ActivityReportReviewModel::query()->sole()->revision]);
    }

    public function test_whoever_hides_while_another_corrects_is_told(): void
    {
        [$report, $activity, $version] = $this->activityByHand();
        $hide = fn () => $this->service()->hide($report, $activity, $version);

        $this->secondWaitsForFirst(fn () => $this->service()->changeByHand($report, $activity, $version, $this->byHand('Otra')), $hide, self::LOCKED_READ);

        $this->assertRefusedAs(ActivityChangedException::class, $hide);
        $this->assertFalse(ActivityReportReviewModel::query()->sole()->is_hidden);
    }

    public function test_a_correction_waits_for_whoever_starts_to_generate_and_is_refused(): void
    {
        [$report, $activity, $version] = $this->activityByHand();
        $correct = fn () => $this->service()->hide($report, $activity, $version);

        $this->secondWaitsForFirst(fn () => $this->app->make(ReportGenerationService::class)->request($report), $correct, self::LOCKED_READ);

        $this->assertRefusedAs(ReportLockedException::class, $correct);
        $this->assertSame([ReportStatus::Generating, false], [ActivityReportModel::query()->sole()->status, ActivityReportReviewModel::query()->sole()->is_hidden]);
    }

    /**
     * What the generation reads is what the correction left, never half of it
     */
    public function test_whoever_generates_waits_for_a_correction(): void
    {
        [$report, $activity, $version] = $this->activityByHand();
        $generate = fn () => $this->app->make(ReportGenerationService::class)->request($report);

        $this->secondWaitsForFirst(fn () => $this->service()->hide($report, $activity, $version), $generate, self::LOCKED_READ);

        $generate();
        $earlier = $this->app->make(DraftRepositoryInterface::class)->earlier($report);
        $this->assertContainsOnlyInstancesOf(ReportActivity::class, $earlier->activities);
        $this->assertTrue(array_first($earlier->reviews)?->isHidden);
    }

    /**
     * @return array{string, string, string} the report, the activity and its version
     */
    private function activityByHand(): array
    {
        $report = $this->report('2026')->id;
        $this->travelTo('2026-06-15 10:00:00');
        $activity = $this->service()->addByHand($report, $this->byHand('Mesa redonda'));

        return [$report, $activity, (string) $this->service()->report($report)->version($activity)];
    }

    private function byHand(string $title): ActivityByHandDTO
    {
        return new ActivityByHandDTO(PeriodActivityKind::Event, new DateTimeImmutable('2026-03-20 18:00'), null, new ActivityReviewDTO(new Corrections($title)));
    }

    private function service(): ActivityReviewService
    {
        return $this->app->make(ActivityReviewService::class);
    }

    /**
     * @param  class-string<\Throwable>  $exception
     */
    private function assertRefusedAs(string $exception, \Closure $write): void
    {
        try {
            $write();
        } catch (\Throwable $refused) {
            $this->assertInstanceOf($exception, $refused);

            return;
        }

        $this->fail('It was written');
    }
}
