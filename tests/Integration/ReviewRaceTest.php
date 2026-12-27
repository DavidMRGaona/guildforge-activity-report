<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PeriodActivities\PeriodActivityKind;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Modules\ActivityReport\Application\DTOs\ActivityByHandDTO;
use Modules\ActivityReport\Application\DTOs\ActivityReviewDTO;
use Modules\ActivityReport\Application\Services\DraftGeneratorInterface;
use Modules\ActivityReport\Domain\Draft\DraftComposer;
use Modules\ActivityReport\Domain\Draft\GeneratedDraft;
use Modules\ActivityReport\Domain\Draft\InternalLife;
use Modules\ActivityReport\Domain\Draft\MemberFigures;
use Modules\ActivityReport\Domain\Draft\MembershipBook;
use Modules\ActivityReport\Domain\Draft\ReadingNotes;
use Modules\ActivityReport\Domain\Draft\ReportActivity;
use Modules\ActivityReport\Domain\Draft\WebReading;
use Modules\ActivityReport\Domain\Editions\EditionContents;
use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\ActivityChangedException;
use Modules\ActivityReport\Domain\Exceptions\ReportChangedException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Exceptions\ReportNotClosedException;
use Modules\ActivityReport\Domain\Exceptions\TextsChangedException;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\DraftRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\ReviewRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\TextsRepositoryInterface;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportReviewModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories\EloquentActivityReportRepository;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories\EloquentDraftRepository;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories\EloquentTextsRepository;
use Modules\ActivityReport\Infrastructure\Services\ActivityReviewService;
use Modules\ActivityReport\Infrastructure\Services\EditionContentsService;
use Modules\ActivityReport\Infrastructure\Services\ReportClosingService;
use Modules\ActivityReport\Infrastructure\Services\ReportGenerationService;
use Modules\ActivityReport\Infrastructure\Services\ReportTextsService;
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

    /** The same, by who only reads: others may too */
    private const string SHARED_READ = '/^select .* from "activity_report_reports" .* for share$/';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(ActivityReportRepositoryInterface::class, EloquentActivityReportRepository::class);
        $this->app->bind(DraftRepositoryInterface::class, EloquentDraftRepository::class);
        $this->app->bind(ReviewRepositoryInterface::class, EloquentDraftRepository::class);
        $this->app->bind(TextsRepositoryInterface::class, EloquentTextsRepository::class);
        $this->app->instance(DraftGeneratorInterface::class, $this->createStub(DraftGeneratorInterface::class));
        $this->app->instance(Dispatcher::class, $this->createStub(Dispatcher::class));
        // Read from its settings otherwise, which live in the other schema
        $timezones = $this->createStub(TimezoneServiceInterface::class);
        $timezones->method('displayTimezone')->willReturn(new DateTimeZone('UTC'));
        $timezones->method('toDisplay')->willReturnArgument(0);
        $timezones->method('displayDayRange')->willReturnCallback(static fn (string $day): array => [new DateTimeImmutable($day), new DateTimeImmutable($day)->modify('+1 day')]);
        $this->app->instance(TimezoneServiceInterface::class, $timezones);
        $this->travelTo(new DateTimeImmutable('2026-06-15 12:00:00'));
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

    public function test_two_people_writing_the_texts_at_once_write_one(): void
    {
        $report = $this->report('2026')->id;
        $write = fn (string $text): \Closure => fn () => $this->app->make(ReportTextsService::class)->save($report, 0, new BoardTexts($text));

        $this->secondWaitsForFirst($write('De la primera'), $write('De la segunda'), self::LOCKED_READ);

        $this->assertRefusedAs(TextsChangedException::class, $write('De la segunda'));
        $this->assertSame('De la primera', $this->app->make(ReportTextsService::class)->of($report)->introduction);
    }

    /**
     * Whatever was on its way when the report is closed finds it closed
     */
    public function test_who_writes_waits_for_who_closes_and_is_refused(): void
    {
        [$report, $activity] = $this->activityByHand();
        ActivityReportModel::query()->update(['generated_at' => '2026-06-15 10:00:00']);
        $this->storeDraft($report);
        $version = (string) $this->service()->report($report)->version($activity);
        $closing = $this->app->make(ReportClosingService::class);
        $seen = $closing->prospect($report)->version;
        $writes = [
            fn () => $this->service()->hide($report, $activity, $version),
            fn () => $this->app->make(ReportTextsService::class)->save($report, 0, new BoardTexts('Tarde')),
            fn () => $this->app->make(ReportGenerationService::class)->request($report),
        ];

        foreach ($writes as $write) {
            $this->secondWaitsForFirst(fn () => $closing->close($report, $seen), $write, self::LOCKED_READ);
            $this->assertRefusedAs(ReportLockedException::class, $write);
            $this->assertSame(ReportStatus::Closed, ActivityReportModel::query()->sole()->status);
            $closing->reopen($report);
            DB::setDefaultConnection(self::FIRST);
        }
    }

    public function test_who_closes_waits_for_who_writes_and_is_told(): void
    {
        [$report] = $this->activityByHand();
        ActivityReportModel::query()->update(['generated_at' => '2026-06-15 10:00:00']);
        $this->storeDraft($report);
        $closing = $this->app->make(ReportClosingService::class);
        $seen = $closing->prospect($report)->version;
        $close = fn () => $closing->close($report, $seen);

        $this->secondWaitsForFirst(fn () => $this->app->make(ReportTextsService::class)->save($report, 0, new BoardTexts('Nueva')), $close, self::LOCKED_READ);

        $this->assertRefusedAs(ReportChangedException::class, $close);
        $this->assertSame(ReportStatus::Draft, ActivityReportModel::query()->sole()->status);
    }

    public function test_who_reopens_waits_for_who_reopened_and_is_told(): void
    {
        [$report] = $this->activityByHand();
        ActivityReportModel::query()->update(['status' => ReportStatus::Closed]);
        $reopen = fn () => $this->app->make(ReportClosingService::class)->reopen($report);

        $this->secondWaitsForFirst($reopen, $reopen, self::LOCKED_READ);

        $this->assertRefusedAs(ReportNotClosedException::class, $reopen);
        $this->assertSame(ReportStatus::Draft, ActivityReportModel::query()->sole()->status);
    }

    /**
     * As a generation leaves it, with what was added by hand already counted
     */
    /**
     * So nothing that is printed is half of what somebody was writing
     */
    public function test_who_reads_an_edition_waits_for_who_writes(): void
    {
        $report = $this->report('2026', generatedAt: '2026-06-01 10:00:00');
        $this->storeDraft($report->id);
        $edition = fn (): EditionContents => $this->app->make(EditionContentsService::class)->of($report->id, Edition::External);

        $this->secondWaitsForFirst(
            fn () => $this->app->make(ReportTextsService::class)->save($report->id, 0, new BoardTexts('Una')),
            $edition,
            self::SHARED_READ,
        );

        $this->assertSame('Una', $edition()->introduction);
    }

    public function test_two_people_read_an_edition_at_once_and_who_writes_waits_for_them(): void
    {
        $report = $this->report('2026', generatedAt: '2026-06-01 10:00:00');
        $this->storeDraft($report->id);
        $read = fn (): ?ActivityReport => $this->app->make(EloquentActivityReportRepository::class)->findForReading($report->id);

        $this->secondWaitsForFirst($read, function () use ($report, $read): void {
            $this->assertInstanceOf(ActivityReport::class, $read());
            $this->app->make(ReportTextsService::class)->save($report->id, 0, new BoardTexts('Una'));
        }, self::LOCKED_READ);
    }

    private function storeDraft(string $report): void
    {
        $earlier = $this->app->make(DraftRepositoryInterface::class)->earlier($report);
        $period = ReportPeriod::calendarYear(2026);
        $draft = new DraftComposer()->compose(new WebReading([], [], [], $period->startsOn, $period->endsOn), new MembershipBook, $earlier->activities, [], $earlier->reviews, $earlier->counted);
        $this->app->make(DraftRepositoryInterface::class)->store($report, new GeneratedDraft($period, new DateTimeImmutable('2026-06-15 10:00:00'), $draft, new MemberFigures, new ReadingNotes, new InternalLife));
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
