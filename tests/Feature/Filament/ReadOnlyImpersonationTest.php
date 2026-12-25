<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature\Filament;

use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\CreateActivityReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\EditActivityReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\EditReportTexts;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ListActivityReports;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ViewActivityReport;
use Modules\ActivityReport\Filament\Support\ClosingActions;
use Modules\ActivityReport\Filament\Support\GenerateAction;
use Modules\ActivityReport\Infrastructure\Jobs\GenerateReportJob;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\ActsWithReportPermissions;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Tests\Support\Modules\ModuleTestCase;

/**
 * An administrator only looking as somebody of the board sees the reports and changes nothing
 */
final class ReadOnlyImpersonationTest extends ModuleTestCase
{
    use ActsWithReportPermissions;
    use CreatesActivityReports;

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    private string $refusal = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([ActivityReportResource::class]);
        $target = $this->userWith(ActivityReportPermissions::MANAGE);
        $target->forceFill(['name' => 'Marta Ejemplo', 'display_name' => 'Marta'])->save();
        $this->actingAs($target);
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $target, ImpersonationMode::ReadOnly, 'log-id');
        $this->refusal = (string) __('filament.impersonation_read_only.refused', ['name' => 'Marta']);
    }

    public function test_creating_does_nothing(): void
    {
        Livewire::test(CreateActivityReport::class)
            ->assertOk()
            ->call('create')
            ->assertNotified($this->refusal);

        $this->assertSame(0, ActivityReportModel::query()->count());
    }

    public function test_editing_does_nothing(): void
    {
        $report = $this->report('2026');

        Livewire::test(EditActivityReport::class, ['record' => $report->getKey()])
            ->assertOk()
            ->fillForm(['fiscal_year' => 'Otro'])
            ->call('save')
            ->assertNotified($this->refusal);

        $this->assertSame('2026', $report->refresh()->fiscal_year);
    }

    public function test_generating_does_nothing(): void
    {
        Queue::fake();
        $report = $this->report('2026');

        Livewire::test(ViewActivityReport::class, ['record' => $report->getKey()])
            ->assertOk()
            ->mountAction(GenerateAction::NAME)
            ->assertMountedActionModalSee('La memoria no se genera mientras impersonas')
            ->call('callMountedAction')
            ->assertNotified($this->refusal);

        $this->assertSame(ReportStatus::Draft, $report->refresh()->status);
        Queue::assertNotPushed(GenerateReportJob::class);
    }

    public function test_writing_the_texts_does_nothing(): void
    {
        $report = $this->report('2026');

        Livewire::test(EditReportTexts::class, ['record' => $report->getKey()])
            ->assertOk()
            ->fillForm(['introduction' => 'Otra'])
            ->call('save')
            ->assertNotified($this->refusal);

        $this->assertDatabaseCount('activity_report_texts', 0);
    }

    /**
     * The dialogs open, since looking at them changes nothing
     */
    public function test_closing_and_reopening_do_nothing(): void
    {
        foreach ([[ReportStatus::Draft, ClosingActions::CLOSE, 'Todavía no se puede cerrar'], [ReportStatus::Closed, ClosingActions::REOPEN, 'Entiendo que la memoria deja de ser definitiva']] as [$status, $action, $text]) {
            $report = $this->report($status === ReportStatus::Draft ? '2026' : '2025', status: $status);

            Livewire::test(ViewActivityReport::class, ['record' => $report->getKey()])
                ->mountAction($action)
                ->assertMountedActionModalSee($text)
                ->set('mountedActions.0.data.confirmation', true)
                ->call('callMountedAction')
                ->assertNotified($this->refusal);

            $this->assertSame($status, $report->refresh()->status);
        }
    }

    public function test_deleting_does_nothing(): void
    {
        $report = $this->report('2026');

        Livewire::test(ListActivityReports::class)
            ->assertOk()
            ->callAction(TestAction::make(DeleteAction::class)->table($report), data: ['confirmation' => true])
            ->assertNotified($this->refusal);
        Livewire::test(EditActivityReport::class, ['record' => $report->getKey()])
            ->callAction(DeleteAction::class, data: ['confirmation' => true])
            ->assertNotified($this->refusal);

        $this->assertModelExists($report);
    }
}
