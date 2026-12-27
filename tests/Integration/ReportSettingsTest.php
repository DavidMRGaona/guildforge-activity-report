<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use App\Application\Authorization\DTOs\MemberMovementDTO;
use App\Application\Authorization\DTOs\MembersByAgeDTO;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\ValueObjects\AgeBands;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\ActivityReport\Application\DTOs\ActivityReportDataDTO;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Application\Services\ReportClosingServiceInterface;
use Modules\ActivityReport\Application\Services\ReportGenerationServiceInterface;
use Modules\ActivityReport\Application\Services\ReportSettingsServiceInterface;
use Modules\ActivityReport\Application\Services\ReportTextsServiceInterface;
use Modules\ActivityReport\Domain\Enums\GenerationProblem;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\SettingsChangedException;
use Modules\ActivityReport\Domain\Exceptions\UnusableSettingsException;
use Modules\ActivityReport\Domain\Settings\ReportSettings;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use Modules\ActivityReport\Tests\Support\WritesReportSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * What the settings decide, and what happens when they are no good
 */
final class ReportSettingsTest extends ModuleTestCase
{
    use CreatesActivityReports;
    use GeneratesReports;
    use WritesReportSettings;

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo($this->at('2027-01-20 10:00'));
        $this->fakeWeb();
    }

    public function test_they_are_saved_over_the_ones_that_were_read(): void
    {
        $read = $this->settings()->forEditing();
        $this->assertTrue($read->isUsable);

        $this->settings()->save(new ReportSettings([0, 18], 9, 'Hola'), $read->version);

        $this->assertSame(['age_bands' => [0, 18], 'fiscal_year_start_month' => 9, 'introduction' => 'Hola'], $this->storedSettings());
        $this->assertSame($this->storedSettings(), $this->settings()->current()->toStored());

        try {
            $this->settings()->save(new ReportSettings, $read->version);
            $this->fail('It was written over what nobody had seen');
        } catch (SettingsChangedException) {
            $this->assertSame(9, $this->settings()->current()->startMonth);
        }
    }

    public function test_what_another_version_of_the_module_stored_is_kept(): void
    {
        $this->storeSettings(['of_another_version' => ['a' => 1]]);

        $this->settings()->save(new ReportSettings(startMonth: 7), $this->settings()->forEditing()->version);

        $this->assertSame(['a' => 1], $this->storedSettings()['of_another_version'] ?? null);
    }

    public function test_the_next_generation_uses_the_bands_and_the_ones_before_stay(): void
    {
        $this->members->movement = $this->movement([0, 14, 31], [1, 4, 5]);
        $draft = $this->generate($this->report('2025'));
        $closed = $this->generate($this->report('2026'));
        $closing = $this->app->make(ReportClosingServiceInterface::class);
        $closing->close($closed->id, $closing->prospect($closed->id)->version);
        $before = DB::table('activity_report_drafts')->orderBy('report_id')->get()->toJson();

        $this->settings()->save(new ReportSettings([0, 18, 26, 65]), $this->settings()->forEditing()->version);
        $this->assertSame($before, DB::table('activity_report_drafts')->orderBy('report_id')->get()->toJson());
        $this->assertSame(ReportStatus::Closed, $closed->refresh()->status);

        $this->members->movement = $this->movement([0, 18, 26, 65], [2, 3, 4, 1]);
        $this->generate($draft);

        $this->assertSame([[0, 14, 31], [0, 14, 31], [0, 18, 26, 65]], array_map(static fn (array $asked): ?array => $asked['bands']?->starts, $this->members->askedMovements));
        $this->assertSame([0, 18, 26, 65], array_column($draft->refresh()->draft->members_by_age ?? [], 'from'));
        $this->assertSame([0, 14, 31], array_column($closed->refresh()->draft->members_by_age ?? [], 'from'));
    }

    /**
     * A worker goes on for an hour: what was saved meanwhile counts, not what it had when it started
     */
    public function test_a_job_already_waiting_uses_what_is_saved_before_it_runs(): void
    {
        config(['queue.default' => 'database']);
        $this->storeSettings(['age_bands' => [0, 14, 31]]);
        $report = $this->report('2026');
        $this->app->make(ReportGenerationServiceInterface::class)->request($report->id);

        // By another process: nothing in this one hears of it
        DB::table('settings')->where('key', 'module_settings:activity-report')->update(['value' => '{"age_bands":[0,50]}']);
        $this->work();

        $this->assertSame([0, 50], $this->members->askedMovements[0]['bands']?->starts);
    }

    #[DataProvider('uselessSettings')]
    public function test_with_settings_that_are_no_good_nothing_is_generated_and_it_is_said(string $stored): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g')]);
        $report = $this->generate($this->report('2026'));
        $before = $this->everything();
        $this->web->asked = [];
        $this->storeRawSettings($stored);
        config(['queue.default' => 'database']);

        $this->travel(1)->days();
        $this->app->make(ReportGenerationServiceInterface::class)->request($report->id);
        // At once: trying again would find the same
        $this->work();

        $report->refresh();
        $this->assertSame([ReportStatus::Draft, GenerationProblem::Settings], [$report->status, $report->generation_problem]);
        $this->assertSame([], $this->web->asked);
        $this->assertSame($before, $this->everything());
        $this->assertDatabaseCount('jobs', 0);

        $this->settings()->save(new ReportSettings, $this->settings()->forEditing()->version);
        config(['queue.default' => 'sync']);
        $this->assertNull($this->generate($report)->generation_problem);
    }

    #[DataProvider('uselessSettings')]
    public function test_with_settings_that_are_no_good_no_report_is_created(string $stored): void
    {
        $this->storeRawSettings($stored);

        try {
            $this->create();
            $this->fail('It was created without its introduction');
        } catch (UnusableSettingsException) {
            $this->assertSame(0, ActivityReportModel::query()->count());
        }

        $this->assertFalse($this->settings()->forEditing()->isUsable);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function uselessSettings(): array
    {
        return [
            'no JSON' => ['{"age_bands":'],
            'nothing in it' => ['null'],
            'a list' => ['[0, 14, 31]'],
            'bands out of order' => ['{"age_bands":[0,31,14]}'],
            'too many bands' => ['{"age_bands":[0,10,20,30,40,50]}'],
            'a month that is none' => ['{"fiscal_year_start_month":13}'],
        ];
    }

    /**
     * It may be there again in a moment, so it is tried again as any other failure
     */
    public function test_when_the_table_cannot_be_read_it_is_tried_again(): void
    {
        config(['queue.default' => 'database']);
        $report = $this->report('2026');
        $this->app->make(ReportGenerationServiceInterface::class)->request($report->id);
        $this->app->instance(ReportSettingsServiceInterface::class, $this->unreachable());

        $this->work();
        $this->assertSame(ReportStatus::Generating, $report->refresh()->status);

        foreach ([1, 2] as $try) {
            $this->travel(5)->minutes();
            $this->work();
        }

        $given = ActivityReportModel::query()->findOrFail($report->id);
        $this->assertSame([ReportStatus::Draft, GenerationProblem::Failed], [$given->status, $given->generation_problem]);
        $this->assertSame([], $this->web->asked);
    }

    public function test_the_introduction_is_copied_when_a_report_is_created_and_never_again(): void
    {
        $this->storeSettings(['introduction' => 'La de siempre.']);
        $id = $this->create();
        $this->assertSame('La de siempre.', $this->texts($id)->introduction);

        $this->storeSettings(['introduction' => 'Otra.']);
        $this->assertSame('La de siempre.', $this->texts($id)->introduction);
        $this->generate(ActivityReportModel::query()->findOrFail($id));
        $this->assertSame('La de siempre.', $this->texts($id)->introduction);

        // The board writes over it as over any other
        $texts = $this->app->make(ReportTextsServiceInterface::class);
        $texts->save($id, $this->texts($id)->revision, new BoardTexts('La de este año.'));
        $this->assertSame('La de este año.', $this->texts($id)->introduction);
        $this->assertSame('Otra.', $this->settings()->current()->introduction);
    }

    public function test_without_an_introduction_a_report_has_no_texts(): void
    {
        $this->create();

        $this->assertDatabaseCount('activity_report_texts', 0);
    }

    private function create(): string
    {
        return $this->app->make(ActivityReportServiceInterface::class)->create(new ActivityReportDataDTO('2026', '2026-01-01', '2026-12-31'))->id;
    }

    private function texts(string $reportId): BoardTexts
    {
        return $this->app->make(ReportTextsServiceInterface::class)->of($reportId);
    }

    private function settings(): ReportSettingsServiceInterface
    {
        return $this->app->make(ReportSettingsServiceInterface::class);
    }

    private function work(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);
    }

    /**
     * What the module keeps of its reports, but for how their generation goes
     */
    private function everything(): string
    {
        $tables = array_filter(array_column(Schema::getTables(), 'name'), static fn (string $table): bool => str_starts_with($table, 'activity_report_') && $table !== 'activity_report_reports');
        sort($tables);

        return implode("\n", array_map(static fn (string $table): string => DB::table($table)->get()->toJson(), $tables));
    }

    /**
     * @param  list<int>  $starts
     * @param  list<int>  $counts
     */
    private function movement(array $starts, array $counts): MemberMovementDTO
    {
        return MemberMovementDTO::known(9, 3, 2, 10, MembershipDay::fromString('2026-12-31'), AssociationMemberCountSource::Register, true, new MembersByAgeDTO(AgeBands::startingAt(...$starts), $counts, 0));
    }

    private function unreachable(): ReportSettingsServiceInterface
    {
        $settings = $this->createStub(ReportSettingsServiceInterface::class);
        $settings->method('current')->willThrowException(new \RuntimeException('The database went away'));

        return $settings;
    }
}
