<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature\Filament;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\PeriodActivities\Services\PeriodActivitiesInterface;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use DateTimeZone;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Modules\ActivityReport\Application\DTOs\ActivityReportDataDTO;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\PeriodOverlapsException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Domain\ValueObjects\FiscalYear;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\CreateActivityReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\EditActivityReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ListActivityReports;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\ActsWithReportPermissions;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\VanishingReportRepository;
use Modules\ActivityReport\Tests\Support\WritesReportSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\PeriodActivities\FakePeriodActivities;

/**
 * «Asociación → Memorias de actividades»: everything needs `activity-report.manage`, and what a
 * report allows depends on its status.
 */
final class ActivityReportResourceTest extends ModuleTestCase
{
    use ActsWithReportPermissions;
    use CreatesActivityReports;
    use WritesReportSettings;

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([ActivityReportResource::class]);
        $this->actingAs($this->userWith(ActivityReportPermissions::MANAGE));
    }

    public function test_it_has_its_slot_in_the_association_group(): void
    {
        $this->assertSame(PanelNavigationGroup::Association->getLabel(), ActivityReportResource::getNavigationGroup());
        $this->assertSame(40, ActivityReportResource::getNavigationSort());
        $this->assertSame('Memorias de actividades', ActivityReportResource::getNavigationLabel());
        $this->assertSame('memoria de actividades', ActivityReportResource::getModelLabel());
        $this->assertSame('memorias de actividades', ActivityReportResource::getPluralModelLabel());
        $this->assertSame('memorias-de-actividades', ActivityReportResource::getSlug());
        $this->assertSame('Memorias de actividades', ActivityReportResource::getBreadcrumb());
    }

    public function test_the_menu_entry_shows_with_the_permission(): void
    {
        $this->get('/admin')->assertOk()->assertSee(ActivityReportResource::getUrl('index'));
    }

    public function test_without_the_permission_there_is_not_even_a_menu_entry(): void
    {
        $this->actingAs($this->userWith());
        $this->get('/admin')->assertOk()->assertDontSee(ActivityReportResource::getUrl('index'));
    }

    public function test_without_the_permission_nothing_is_reachable(): void
    {
        $report = $this->report('2026');
        $this->actingAs($this->userWith());

        $this->assertFalse(ActivityReportResource::canViewAny());
        $this->assertFalse(ActivityReportResource::canView($report));
        $this->assertFalse(ActivityReportResource::canCreate());
        $this->assertFalse(ActivityReportResource::canEdit($report));
        $this->assertFalse(ActivityReportResource::canDelete($report));
        Livewire::test(ListActivityReports::class)->assertForbidden();
        Livewire::test(CreateActivityReport::class)->assertForbidden();
        Livewire::test(EditActivityReport::class, ['record' => $report->getKey()])->assertForbidden();
    }

    public function test_the_list_shows_the_latest_period_first(): void
    {
        $old = $this->report('2025', status: ReportStatus::Closed, generatedAt: new DateTimeImmutable('2026-01-10 23:30:00', new DateTimeZone('UTC')));
        $new = $this->report('2026');

        Livewire::test(ListActivityReports::class)
            ->assertCanSeeTableRecords([$new, $old], inOrder: true)
            ->assertTableColumnStateSet('period', '01/01/2025 – 31/12/2025', $old)
            ->assertTableColumnFormattedStateSet('status', 'Cerrada', $old)
            ->assertTableColumnFormattedStateSet('status', 'Borrador', $new)
            // An instant, shown in the display zone: already the next day there
            ->assertTableColumnFormattedStateSet('generated_at', '11/01/2026 00:30', $old)
            ->assertSee('Sin generar')
            ->searchTable('2025')
            ->assertCanSeeTableRecords([$old])
            ->assertCanNotSeeTableRecords([$new]);
    }

    /**
     * The website had nothing the year before (ProposedPeriodTest says which one it is)
     */
    public function test_a_new_report_starts_with_the_year_proposed(): void
    {
        Livewire::test(CreateActivityReport::class)
            ->assertSee('Se propone el último ejercicio que ha terminado')
            ->assertFormSet(['fiscal_year' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'])
            ->call('create')
            ->assertHasNoFormErrors();

        $report = ActivityReportModel::query()->sole();
        $this->assertSame('2026', $report->fiscal_year);
        $this->assertSame(['2026-01-01', '2026-12-31'], [$report->starts_on->format('Y-m-d'), $report->ends_on->format('Y-m-d')]);
        $this->assertSame(ReportStatus::Draft, $report->status);
    }

    public function test_the_year_proposed_follows_the_month_of_the_settings_and_is_asked_once(): void
    {
        $this->storeSettings(['fiscal_year_start_month' => 9]);
        $web = new FakePeriodActivities;
        $this->app->instance(PeriodActivitiesInterface::class, $web->failed('core.event', 'Eventos'));

        Livewire::test(CreateActivityReport::class)->assertFormSet(['fiscal_year' => '2024-2025', 'starts_on' => '2024-09-01', 'ends_on' => '2025-08-31']);
        $this->assertCount(1, $web->asked);
    }

    public function test_editing_proposes_nothing(): void
    {
        Livewire::test(EditActivityReport::class, ['record' => $this->report('2026')->getKey()])->assertDontSee('Se propone el último ejercicio');
    }

    /**
     * The days offered may be those of another month, and nothing written would be saved
     */
    public function test_settings_that_are_no_good_are_said_on_opening_the_form(): void
    {
        $record = $this->report('2025')->getKey();
        Livewire::test(CreateActivityReport::class)->assertDontSee('Los ajustes guardados no valen');

        $this->storeRawSettings('{"fiscal_year_start_month":13}');

        Livewire::test(CreateActivityReport::class)
            ->assertSee('Los ajustes guardados no valen')
            ->assertSee('revisa los ajustes y guárdalos');
        // They change nothing of a report that already exists
        Livewire::test(EditActivityReport::class, ['record' => $record])->assertDontSee('Los ajustes guardados no valen');
    }

    public function test_with_settings_that_are_no_good_it_says_why_no_report_is_created(): void
    {
        $this->storeRawSettings('{"age_bands":[5]}');

        Livewire::test(CreateActivityReport::class)
            ->call('create')
            ->assertNotified('No se ha creado la memoria: sus ajustes no valen')
            ->assertFormSet(['fiscal_year' => '2026']);

        $this->assertSame(0, ActivityReportModel::query()->count());
    }

    public function test_the_fiscal_year_follows_the_period_until_somebody_changes_it(): void
    {
        Livewire::test(CreateActivityReport::class)
            // Moving to the next year goes through a period that ends before it starts
            ->fillForm(['starts_on' => '2027-01-01'])
            ->assertFormSet(['fiscal_year' => '2026'])
            ->fillForm(['ends_on' => '2027-12-31'])
            ->assertFormSet(['fiscal_year' => '2027'])
            ->fillForm(['ends_on' => '2028-08-31'])
            ->assertFormSet(['fiscal_year' => '2027-2028'])
            ->fillForm(['fiscal_year' => 'Curso 27'])
            ->fillForm(['ends_on' => '2027-12-31'])
            ->assertFormSet(['fiscal_year' => 'Curso 27'])
            // Emptied, it is filled in again
            ->fillForm(['fiscal_year' => ''])
            ->fillForm(['starts_on' => '2026-09-01'])
            ->assertFormSet(['fiscal_year' => '2026-2027']);
    }

    public function test_a_fiscal_year_written_by_hand_stays_even_when_it_matches_the_suggestion_later(): void
    {
        Livewire::test(CreateActivityReport::class)
            ->fillForm(['fiscal_year' => '2027'])
            ->fillForm(['starts_on' => '2027-01-01'])
            ->fillForm(['ends_on' => '2027-12-31'])
            ->fillForm(['ends_on' => '2028-08-31'])
            ->assertFormSet(['fiscal_year' => '2027']);

        // The same, with the text and the day arriving in one request, whatever their order
        Livewire::test(CreateActivityReport::class)
            ->set(['data.ends_on' => '2027-12-31', 'data.fiscal_year' => '2026-2027'])
            ->fillForm(['ends_on' => '2028-08-31'])
            ->assertFormSet(['fiscal_year' => '2026-2027']);
    }

    public function test_editing_keeps_a_fiscal_year_somebody_wrote_and_follows_the_period_otherwise(): void
    {
        $written = $this->report('Curso 26', '2026-01-01', '2026-12-31');
        $suggested = $this->report('2025');

        Livewire::test(EditActivityReport::class, ['record' => $written->getKey()])
            ->assertFormSet(['fiscal_year' => 'Curso 26', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'])
            ->fillForm(['ends_on' => '2027-06-30'])
            ->assertFormSet(['fiscal_year' => 'Curso 26'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('2027-06-30', $written->refresh()->ends_on->format('Y-m-d'));

        Livewire::test(EditActivityReport::class, ['record' => $suggested->getKey()])
            ->fillForm(['starts_on' => '2024-09-01'])
            ->assertFormSet(['fiscal_year' => '2024-2025']);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('invalidInput')]
    public function test_it_refuses_invalid_input(array $input, string $field): void
    {
        Livewire::test(CreateActivityReport::class)
            ->fillForm($input)
            ->call('create')
            ->assertHasFormErrors([$field]);

        $this->assertSame(0, ActivityReportModel::query()->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidInput(): array
    {
        return [
            'no fiscal year' => [['fiscal_year' => ''], 'fiscal_year'],
            'fiscal year of Unicode spaces' => [['fiscal_year' => "\u{2003}\u{2003}"], 'fiscal_year'],
            'fiscal year too long' => [['fiscal_year' => str_repeat('a', 51)], 'fiscal_year'],
            'fiscal year with a control character' => [['fiscal_year' => "2026\x07"], 'fiscal_year'],
            'no start' => [['starts_on' => null], 'starts_on'],
            'no end' => [['ends_on' => null], 'ends_on'],
            'ends before it starts' => [['ends_on' => '2025-12-31'], 'ends_on'],
        ];
    }

    public function test_the_form_says_which_report_the_period_overlaps(): void
    {
        $report = $this->report('2025');
        $this->report('2026');

        Livewire::test(CreateActivityReport::class)
            ->fillForm(['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'])
            ->call('create')
            ->assertHasFormErrors(['ends_on'])
            ->assertSee('El periodo se solapa con el de la memoria "2026" (01/01/2026 – 31/12/2026).');

        Livewire::test(EditActivityReport::class, ['record' => $report->getKey()])
            ->fillForm(['ends_on' => '2026-01-01'])
            ->call('save')
            ->assertHasFormErrors(['ends_on'])
            ->fillForm(['ends_on' => '2025-12-31'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(2, ActivityReportModel::query()->count());
    }

    public function test_only_a_draft_offers_editing_and_one_being_generated_offers_no_deletion(): void
    {
        $draft = $this->report('2024');
        $closed = $this->report('2025', status: ReportStatus::Closed);
        $generating = $this->report('2026', status: ReportStatus::Generating);

        foreach ([[$draft, true, true], [$closed, false, true], [$generating, false, false]] as [$report, $edit, $delete]) {
            $this->assertSame($edit, ActivityReportResource::canEdit($report));
            $this->assertSame($delete, ActivityReportResource::canDelete($report));

            $list = Livewire::test(ListActivityReports::class);
            $page = $list->instance();
            $this->assertInstanceOf(ListActivityReports::class, $page);
            // The test's own record: Filament remembers a grouped action's visibility by object
            $this->assertSame($edit, $page->getTable()->getAction('edit')?->record($report)->isVisible());
            $this->assertSame($delete, $page->getTable()->getAction('delete')?->record($report)->isVisible());
        }

        Livewire::test(EditActivityReport::class, ['record' => $draft->getKey()])->assertOk();
        Livewire::test(EditActivityReport::class, ['record' => $closed->getKey()])->assertForbidden();
        Livewire::test(EditActivityReport::class, ['record' => $generating->getKey()])->assertForbidden();
        $this->assertFalse(ActivityReportResource::canDeleteAny(), 'Deleted one at a time, with its box');
    }

    /**
     * «Ver detalles» hides itself where every column shows: alone in the menu, it would leave it empty
     */
    public function test_no_row_ever_has_an_empty_menu(): void
    {
        foreach (ReportStatus::cases() as $status) {
            $report = $this->report('2026', status: $status);
            $page = Livewire::test(ListActivityReports::class)->instance();
            $this->assertInstanceOf(ListActivityReports::class, $page);

            $this->assertTrue($page->getTable()->getAction('view')?->record($report)->isVisible(), $status->value);
            $this->assertSame(ActivityReportResource::getUrl('view', ['record' => $report]), $page->getTable()->getRecordUrl($report));
            $report->delete();
        }
    }

    #[DataProvider('lockedStatuses')]
    public function test_a_report_that_stopped_being_a_draft_while_its_page_was_open_is_not_saved_and_says_why(ReportStatus $status): void
    {
        $report = $this->report('2026');
        $page = Livewire::test(EditActivityReport::class, ['record' => $report->getKey()])
            ->fillForm(['fiscal_year' => 'Otro']);
        $report->forceFill(['status' => $status])->save();

        $page->fillForm(['ends_on' => '2026-06-30'])
            ->call('save')
            ->assertOk()
            ->assertNotified('La memoria ya no es un borrador y no se puede editar');

        $this->assertSame('2026', $report->refresh()->fiscal_year);
        $this->assertSame('2026-12-31', $report->ends_on->format('Y-m-d'));
    }

    /**
     * @return array<string, array{ReportStatus}>
     */
    public static function lockedStatuses(): array
    {
        return ['generating' => [ReportStatus::Generating], 'closed' => [ReportStatus::Closed]];
    }

    public function test_a_report_that_starts_being_generated_with_its_dialog_open_is_not_deleted_and_says_why(): void
    {
        $refusal = 'La memoria se está generando y no se puede borrar';
        $report = $this->report('2026');
        $dialog = Livewire::test(ListActivityReports::class)
            ->mountAction(TestAction::make(DeleteAction::class)->table($report))
            ->setActionData(['confirmation' => true]);
        $list = Livewire::test(ListActivityReports::class);
        $pageDialog = Livewire::test(EditActivityReport::class, ['record' => $report->getKey()])
            ->mountAction(DeleteAction::class)
            ->setActionData(['confirmation' => true]);
        $report->forceFill(['status' => ReportStatus::Generating])->save();

        $dialog->call('callMountedAction')->assertNotified($refusal)->assertActionNotMounted();
        $pageDialog->call('callMountedAction')->assertNotified($refusal)->assertActionNotMounted();
        // The list as it was drawn, with «Borrar» still in the menu
        $list->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => $report->id])
            ->assertNotified($refusal)
            ->assertActionNotMounted();

        $this->assertModelExists($report);
    }

    public function test_a_report_somebody_else_deleted_first_is_said_to_be_deleted(): void
    {
        $deleted = (string) __('filament-actions::delete.single.notifications.deleted.title');
        $report = $this->report('2026');
        $dialog = Livewire::test(ListActivityReports::class)
            ->mountAction(TestAction::make(DeleteAction::class)->table($report))
            ->setActionData(['confirmation' => true]);
        $list = Livewire::test(ListActivityReports::class);
        $report->delete();

        $dialog->call('callMountedAction')->assertNotified($deleted)->assertActionNotMounted();
        $list->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => $report->id])
            ->assertNotified($deleted)
            ->assertActionNotMounted();
    }

    public function test_a_report_deleted_while_its_page_was_open_is_not_found(): void
    {
        $report = $this->report('2026');
        $page = Livewire::test(EditActivityReport::class, ['record' => $report->getKey()]);
        $report->delete();

        $page->call('save')->assertNotFound();
    }

    public function test_whoever_loses_the_permission_with_a_page_open_is_refused(): void
    {
        $report = $this->report('2026');
        $user = $this->userWith(ActivityReportPermissions::MANAGE);
        $this->actingAs($user);
        $create = Livewire::test(CreateActivityReport::class)
            ->fillForm(['fiscal_year' => '2030', 'starts_on' => '2030-01-01', 'ends_on' => '2030-12-31']);
        $save = Livewire::test(EditActivityReport::class, ['record' => $report->getKey()])->fillForm(['fiscal_year' => 'Otro']);
        $deleteFromPage = Livewire::test(EditActivityReport::class, ['record' => $report->getKey()])
            ->mountAction(DeleteAction::class)
            ->setActionData(['confirmation' => true]);
        $deleteFromList = Livewire::test(ListActivityReports::class)
            ->mountAction(TestAction::make(DeleteAction::class)->table($report))
            ->setActionData(['confirmation' => true]);
        $list = Livewire::test(ListActivityReports::class);

        $user->roles()->detach();
        $this->app->make(AuthorizationServiceInterface::class)->invalidateCacheFor($user);
        $this->actingAs(UserModel::query()->findOrFail($user->id));

        $create->call('create')->assertForbidden();
        $save->call('save')->assertForbidden();
        $deleteFromPage->call('callMountedAction')->assertForbidden();
        $deleteFromList->call('callMountedAction')->assertForbidden();
        $list->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => $report->id])->assertForbidden();

        $this->assertSame(['2026'], ActivityReportModel::query()->pluck('fiscal_year')->all());
    }

    public function test_a_report_deleted_while_it_was_being_saved_is_no_server_error(): void
    {
        $report = $this->report('2026');
        // Gone between reading the page and the service's own reading
        $this->app->instance(ActivityReportRepositoryInterface::class, new VanishingReportRepository);

        Livewire::test(EditActivityReport::class, ['record' => $report->getKey()])
            ->fillForm(['fiscal_year' => 'Otro'])
            ->call('save')
            ->assertNotified('La memoria ya no es un borrador y no se puede editar')
            ->assertRedirect(ActivityReportResource::getUrl('index'));
    }

    public function test_what_the_service_refuses_at_the_last_moment_is_said_and_never_a_server_error(): void
    {
        $report = $this->report('2025');
        $this->app->instance(ActivityReportServiceInterface::class, $this->changedMeanwhile());

        Livewire::test(CreateActivityReport::class)
            ->call('create')
            ->assertHasFormErrors(['ends_on']);
        Livewire::test(EditActivityReport::class, ['record' => $report->getKey()])
            ->call('save')
            ->assertNotified('La memoria ya no es un borrador y no se puede editar');
        Livewire::test(ListActivityReports::class)
            ->callAction(TestAction::make(DeleteAction::class)->table($report), data: ['confirmation' => true])
            ->assertNotified('La memoria se está generando y no se puede borrar');

        $this->assertSame([$report->id], ActivityReportModel::query()->pluck('id')->all());
    }

    #[DataProvider('deletableStatuses')]
    public function test_deleting_needs_its_box_ticked(ReportStatus $status): void
    {
        $report = $this->report('2026', status: $status);

        foreach ([[], ['confirmation' => false]] as $data) {
            Livewire::test(ListActivityReports::class)
                ->callAction(TestAction::make(DeleteAction::class)->table($report), data: $data)
                ->assertHasFormErrors(['confirmation' => 'Marca la casilla para borrar la memoria.']);
            $this->assertModelExists($report);
        }

        Livewire::test(ListActivityReports::class)
            ->callAction(TestAction::make(DeleteAction::class)->table($report), data: ['confirmation' => true])
            ->assertHasNoFormErrors()
            ->assertNotified();
        $this->assertModelMissing($report);
    }

    /**
     * @return array<string, array{ReportStatus}>
     */
    public static function deletableStatuses(): array
    {
        return ['draft' => [ReportStatus::Draft], 'closed' => [ReportStatus::Closed]];
    }

    public function test_a_draft_is_deleted_from_its_page_too_with_the_same_box(): void
    {
        $report = $this->report('2026');

        Livewire::test(EditActivityReport::class, ['record' => $report->getKey()])
            ->callAction(DeleteAction::class, data: ['confirmation' => false])
            ->assertHasFormErrors(['confirmation']);
        $this->assertModelExists($report);

        Livewire::test(EditActivityReport::class, ['record' => $report->getKey()])
            ->callAction(DeleteAction::class, data: ['confirmation' => true])
            ->assertRedirect(ActivityReportResource::getUrl('index'));
        $this->assertModelMissing($report);
    }

    public function test_nothing_is_deleted_in_bulk(): void
    {
        $this->report('2026');
        $page = Livewire::test(ListActivityReports::class)->instance();
        $this->assertInstanceOf(ListActivityReports::class, $page);

        $this->assertSame([], $page->getTable()->getFlatBulkActions());
        $this->assertNotNull($page->getTable()->getAction(EditAction::getDefaultName() ?? ''));
    }

    /**
     * The service as it answers when somebody else got there between the page's checks and the write
     */
    private function changedMeanwhile(): ActivityReportServiceInterface
    {
        return new class implements ActivityReportServiceInterface
        {
            public function proposedPeriod(): ReportPeriod
            {
                return ReportPeriod::fiscalYear(2026);
            }

            public function overlapping(ReportPeriod $period, ?string $exceptId = null): ?ActivityReport
            {
                return null;
            }

            public function create(ActivityReportDataDTO $data): ActivityReport
            {
                throw PeriodOverlapsException::with(ActivityReport::draft('other', FiscalYear::of('2026'), ReportPeriod::fiscalYear(2026)));
            }

            public function update(string $id, ActivityReportDataDTO $data): ActivityReport
            {
                throw ReportLockedException::whileItIs(ReportStatus::Closed);
            }

            public function delete(string $id): void
            {
                throw ReportLockedException::whileItIs(ReportStatus::Generating);
            }
        };
    }
}
