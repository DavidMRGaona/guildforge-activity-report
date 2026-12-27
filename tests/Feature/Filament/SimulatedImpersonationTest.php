<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature\Filament;

use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Modules\ActivityReport\Application\Services\ReportClosingServiceInterface;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Filament\Pages\ActivityReportSettingsPage;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\CreateActivityReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\EditActivityReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\EditReportTexts;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ListActivityReports;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ViewActivityReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\RelationManagers\ActivitiesRelationManager;
use Modules\ActivityReport\Filament\Support\ClosingActions;
use Modules\ActivityReport\Filament\Support\GenerateAction;
use Modules\ActivityReport\Filament\Support\ReviewActions;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportReviewModel;
use Modules\ActivityReport\Tests\Support\ActsWithReportPermissions;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use Modules\ActivityReport\Tests\Support\WritesReportSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Ejecutar y deshacer»: while an administrator simulates as somebody of the board every write
 * runs and nothing of it stays. Through real requests, since the undoing lives in the middleware;
 * each one is made without the impersonation too, so none passes for never having written.
 */
final class SimulatedImpersonationTest extends ModuleTestCase
{
    use ActsWithReportPermissions;
    use CreatesActivityReports;
    use GeneratesReports;
    use WritesReportSettings;

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    private UserModel $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([ActivityReportResource::class], [ActivityReportSettingsPage::class]);
        $this->target = $this->userWith(ActivityReportPermissions::MANAGE);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function whoWrites(): array
    {
        return ['simulating' => [true], 'being that person' => [false]];
    }

    #[DataProvider('whoWrites')]
    public function test_creating(bool $simulated): void
    {
        $this->enter($simulated);

        $this->write(ActivityReportResource::getUrl('create'), CreateActivityReport::class, [], [['create', []]]);

        $this->assertSame($simulated ? 0 : 1, ActivityReportModel::query()->count());
    }

    #[DataProvider('whoWrites')]
    public function test_editing(bool $simulated): void
    {
        $report = $this->report('2026');
        $this->enter($simulated);

        $this->write(ActivityReportResource::getUrl('edit', ['record' => $report]), EditActivityReport::class, ['data.fiscal_year' => 'Otro'], [['save', []]]);

        $this->assertSame($simulated ? '2026' : 'Otro', $report->refresh()->fiscal_year);
    }

    #[DataProvider('whoWrites')]
    public function test_deleting(bool $simulated): void
    {
        $report = $this->report('2026');
        $this->enter($simulated);

        $this->write(ActivityReportResource::getUrl('index'), ListActivityReports::class, [
            'mountedActions' => [['name' => 'delete', 'arguments' => [], 'context' => ['table' => true, 'recordKey' => $report->id], 'data' => ['confirmation' => true]]],
        ], [['callMountedAction', []]]);

        $this->assertSame($simulated ? 1 : 0, ActivityReportModel::query()->count());
    }

    /**
     * Its work would never run in the queue, so nothing stays «generating» (ViewActivityReportTest: and it is said)
     */
    #[DataProvider('whoWrites')]
    public function test_generating(bool $simulated): void
    {
        config(['queue.default' => 'database']);
        $report = $this->report('2026');
        $this->enter($simulated);

        $this->write(ActivityReportResource::getUrl('view', ['record' => $report]), ViewActivityReport::class, [], [['mountAction', [GenerateAction::NAME]]]);

        $this->assertSame($simulated ? ReportStatus::Draft : ReportStatus::Generating, $report->refresh()->status);
        $this->assertSame($simulated ? 0 : 1, DB::table('jobs')->where('payload', 'like', '%GenerateReportJob%')->count());
    }

    /**
     * What the board says of an activity, through the table of the page
     */
    #[DataProvider('whoWrites')]
    public function test_reviewing_an_activity(bool $simulated): void
    {
        $this->fakeWeb();
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g')]);
        $report = $this->generate($this->report('2026'));
        $game = $this->stored($report, 'g');
        $this->enter($simulated);

        $this->write(ActivityReportResource::getUrl('view', ['record' => $report]), ActivitiesRelationManager::class, ['activeTab' => 'games'], [['mountAction', [ReviewActions::HIDE, [], ['table' => true, 'recordKey' => $game->id]]]]);

        $this->assertSame($simulated ? 0 : 1, ActivityReportReviewModel::query()->count());
    }

    #[DataProvider('whoWrites')]
    public function test_writing_the_texts(bool $simulated): void
    {
        $report = $this->report('2026');
        $this->enter($simulated);

        $this->write(ActivityReportResource::getUrl('texts', ['record' => $report]), EditReportTexts::class, ['data.introduction' => 'Otra'], [['save', []]]);

        $this->assertDatabaseCount('activity_report_texts', $simulated ? 0 : 1);
    }

    #[DataProvider('whoWrites')]
    public function test_closing(bool $simulated): void
    {
        $this->fakeWeb();
        $report = $this->generate($this->report('2026'));
        $version = $this->app->make(ReportClosingServiceInterface::class)->prospect($report->id)->version;
        $this->enter($simulated);

        $this->write(ActivityReportResource::getUrl('view', ['record' => $report]), ViewActivityReport::class, [
            'mountedActions' => [['name' => ClosingActions::CLOSE, 'arguments' => [], 'context' => [], 'data' => ['version' => $version]]],
        ], [['callMountedAction', []]]);

        $this->assertSame($simulated ? ReportStatus::Draft : ReportStatus::Closed, $report->refresh()->status);
    }

    #[DataProvider('whoWrites')]
    public function test_reopening(bool $simulated): void
    {
        $report = $this->report('2026', status: ReportStatus::Closed);
        $this->enter($simulated);

        $this->write(ActivityReportResource::getUrl('view', ['record' => $report]), ViewActivityReport::class, [
            'mountedActions' => [['name' => ClosingActions::REOPEN, 'arguments' => [], 'context' => [], 'data' => ['confirmation' => true]]],
        ], [['callMountedAction', []]]);

        $this->assertSame($simulated ? ReportStatus::Closed : ReportStatus::Draft, $report->refresh()->status);
    }

    #[DataProvider('whoWrites')]
    public function test_saving_the_settings(bool $simulated): void
    {
        $this->enter($simulated);

        $this->write(ActivityReportSettingsPage::getUrl(), ActivityReportSettingsPage::class, ['data.start_month' => 9], [['save', []]]);

        $this->assertSame($simulated ? null : 9, $this->storedSetting('fiscal_year_start_month'));
    }

    private function enter(bool $simulated): void
    {
        if (! $simulated) {
            $this->actingAs($this->target);

            return;
        }

        $admin = UserModel::factory()->admin()->create();
        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($admin, $this->target, ImpersonationMode::Simulate);
    }

    /**
     * Opens the page and sends it what the browser would
     *
     * @param  class-string  $page
     * @param  array<string, mixed>  $updates
     * @param  list<array{string, list<mixed>}>  $calls
     */
    private function write(string $url, string $page, array $updates, array $calls): void
    {
        $html = (string) $this->get($url)->assertOk()->getContent();

        $this->withHeaders(['X-Livewire' => 'true'])->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => $this->snapshot($html, $page),
                'updates' => $updates,
                'calls' => array_map(static fn (array $call): array => ['path' => '', 'method' => $call[0], 'params' => $call[1]], $calls),
            ]],
        ])->assertOk();
    }

    private function snapshot(string $html, string $page): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

        foreach ($matches[1] as $encoded) {
            $snapshot = html_entity_decode($encoded, ENT_QUOTES);
            $decoded = json_decode($snapshot, true);

            $name = is_array($decoded) ? ($decoded['memo']['name'] ?? '') : '';

            // Livewire names it by its class or by the class in kebab case with dots
            if (is_string($name) && $this->letters($name) === $this->letters($page)) {
                return $snapshot;
            }
        }

        $this->fail("The page has no {$page} component");
    }

    private function letters(string $name): string
    {
        return strtolower((string) preg_replace('/[^a-z]/i', '', $name));
    }
}
