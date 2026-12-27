<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature\Filament;

use App\Application\Authorization\DTOs\MemberMovementDTO;
use App\Application\Authorization\DTOs\MembersByAgeDTO;
use App\Application\PeriodActivities\DTOs\ActivityCampaignDTO;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\ValueObjects\AgeBands;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\ActionGroup;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Modules\ActivityReport\Application\Services\ReportGenerationServiceInterface;
use Modules\ActivityReport\Domain\Enums\GenerationProblem;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ViewActivityReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\RelationManagers\ActivitiesRelationManager;
use Modules\ActivityReport\Filament\Support\GenerateAction;
use Modules\ActivityReport\Infrastructure\Jobs\GenerateReportJob;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\ActsWithReportPermissions;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The page of a report: generating it, what it says as a whole and its activities by section
 */
final class ViewActivityReportTest extends ModuleTestCase
{
    use ActsWithReportPermissions;
    use CreatesActivityReports;
    use GeneratesReports;

    private const string EVENT = '019b0000-0000-7000-8000-0000000000e1';

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo($this->at('2026-06-15 10:00'));
        $this->registerOnAdminPanel([ActivityReportResource::class]);
        $this->fakeWeb();
        $this->actingAs($this->userWith(ActivityReportPermissions::MANAGE));
    }

    public function test_a_report_that_was_never_generated_says_so_and_offers_to(): void
    {
        $report = $this->report('2026');

        $this->page($report)
            ->assertSee('Esta memoria está sin generar')
            ->assertActionHasLabel(GenerateAction::NAME, 'Generar');
        $this->assertFalse(ActivitiesRelationManager::canViewForRecord($report, ViewActivityReport::class));
    }

    public function test_generating_shows_it_and_asks_again_until_it_ends(): void
    {
        Queue::fake();
        $report = $this->report('2026');
        $page = $this->page($report)->assertDontSeeHtml('wire:poll');

        $page->callAction(GenerateAction::NAME)
            ->assertNotified('La memoria se está generando')
            ->assertRedirect(ActivityReportResource::getUrl('view', ['record' => $report]));

        $page = $this->page($report)
            ->assertSee('Generando…')
            ->assertSeeHtml('wire:poll.4s')
            ->assertActionHidden(GenerateAction::NAME)
            ->assertActionHidden('edit');

        Queue::assertPushed(GenerateReportJob::class, 1);
        $job = Queue::pushed(GenerateReportJob::class)->sole();
        $this->assertInstanceOf(GenerateReportJob::class, $job);
        $job->handle($this->app->make(ReportGenerationServiceInterface::class));

        $page->call('$refresh')
            ->assertDontSee('Generando…')
            ->assertDontSeeHtml('wire:poll')
            ->assertSee('Resumen')
            ->assertActionHasLabel(GenerateAction::NAME, 'Regenerar');
    }

    public function test_whoever_arrives_second_is_told_that_it_is_already_being_generated(): void
    {
        Queue::fake();
        $report = $this->report('2026');
        $page = $this->page($report);
        $report->forceFill(['status' => ReportStatus::Generating, 'generation_id' => '019b0000-0000-7000-8000-000000000001', 'generation_requested_at' => now()])->save();

        // The button is no longer there for whoever presses it, and the page says why
        $page->call('mountAction', GenerateAction::NAME)->assertSee('Generando…');

        Queue::assertNotPushed(GenerateReportJob::class);
        $this->assertSame('019b0000-0000-7000-8000-000000000001', $report->refresh()->generation_id);
    }

    public function test_only_with_the_permission_checked_on_the_server_too(): void
    {
        Queue::fake();
        $report = $this->report('2026');
        $page = $this->page($report);

        $this->actingAs($this->userWith());
        $page->call('mountAction', GenerateAction::NAME)->assertForbidden();
        Livewire::test(ViewActivityReport::class, ['record' => $report->getKey()])->assertForbidden();

        $this->assertSame(ReportStatus::Draft, $report->refresh()->status);
        Queue::assertNotPushed(GenerateReportJob::class);
    }

    /**
     * Who may see the report but not generate it
     */
    public function test_generating_asks_its_own_permission(): void
    {
        Queue::fake();
        $report = $this->report('2026');
        Gate::before(static fn (UserModel $user, string $ability): ?bool => $ability === 'generate' ? false : null);

        $this->page($report)
            ->assertOk()
            ->assertActionHidden(GenerateAction::NAME)
            ->call('mountAction', GenerateAction::NAME)
            ->call('callMountedAction');

        $this->assertSame(ReportStatus::Draft, $report->refresh()->status);
        Queue::assertNotPushed(GenerateReportJob::class);
    }

    public function test_one_that_will_never_end_is_said_and_can_be_generated_again(): void
    {
        Queue::fake();
        $report = $this->report('2026');
        $this->app->make(ReportGenerationServiceInterface::class)->request($report->id);
        $page = $this->page($report)->assertSeeHtml('wire:poll')->assertActionHidden(GenerateAction::NAME);

        $this->travel(2)->hours();

        $page->call('$refresh')
            ->assertSee('La generación no ha llegado a empezar')
            ->assertDontSee('Generando…')
            ->assertDontSeeHtml('wire:poll')
            ->assertActionVisible(GenerateAction::NAME)
            ->callAction(GenerateAction::NAME)
            ->assertNotified('La memoria se está generando');
        Queue::assertPushed(GenerateReportJob::class, 2);
    }

    public function test_a_screen_reader_is_told_when_it_begins_and_how_it_ends(): void
    {
        $report = $this->report('2026');
        $status = static fn (string $text): string => '<div class="fi-sr-only" role="status">'.$text.'</div>';
        $page = $this->page($report)->assertSeeHtml($status(''));

        $report->forceFill(['status' => ReportStatus::Generating, 'generation_id' => '019b0000-0000-7000-8000-000000000001', 'generation_requested_at' => now()])->save();
        $page->call('$refresh')->assertSeeHtml($status('Generando…'));

        $report->forceFill(['status' => ReportStatus::Draft, 'generation_id' => null, 'generation_problem' => GenerationProblem::Failed])->save();
        $page->call('$refresh')->assertSeeHtml($status('No se ha podido generar la memoria'));

        $this->generate($report);
        $page->call('$refresh')->assertSeeHtml($status('La memoria está generada'));
    }

    public function test_while_simulating_it_says_that_nothing_is_generated(): void
    {
        $report = $this->report('2026');
        $target = $this->userWith(ActivityReportPermissions::MANAGE);
        $this->actingAs($target);
        $this->app->make(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $target, ImpersonationMode::Simulate, 'log-id');

        $this->page($report)
            ->mountAction(GenerateAction::NAME)
            // Its dialog has nothing to press; called anyway, the service refuses too
            ->assertMountedActionModalSee('La memoria no se genera mientras impersonas')
            ->assertMountedActionModalDontSeeHtml('type="submit"')
            ->call('callMountedAction')
            ->assertNoRedirect();

        $this->assertSame(ReportStatus::Draft, $report->refresh()->status);
    }

    public function test_a_closed_report_is_seen_and_not_generated(): void
    {
        $this->page($this->report('2026', status: ReportStatus::Closed))
            ->assertOk()
            ->assertActionHidden(GenerateAction::NAME);
    }

    public function test_a_problem_is_said_in_words(): void
    {
        foreach ([
            [GenerationProblem::Failed, 'No se ha podido generar la memoria'],
            [GenerationProblem::Interrupted, 'La generación se ha quedado a medias'],
            [GenerationProblem::NeverStarted, 'La generación no ha llegado a empezar'],
        ] as [$problem, $text]) {
            $report = $this->report('2026');
            $report->forceFill(['generation_problem' => $problem])->save();

            $this->page($report)->assertSee($text)->assertActionVisible(GenerateAction::NAME);
        }
    }

    public function test_the_summary_says_at_least_and_what_is_missing(): void
    {
        $this->members->movement = MemberMovementDTO::known(10, 3, 2, 11, MembershipDay::fromString('2026-06-15'), AssociationMemberCountSource::Register, true, new MembersByAgeDTO(AgeBands::startingAt(0, 14, 31), [1, 4, 5], 1));
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT)]);
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('g1', players: [$this->account(), $this->account()], guests: 1, unidentified: 1),
            $this->webGame('autumn', at: '2026-10-01 18:00'),
        ]);
        $this->web->failed('tournaments.tournament', 'Torneos')->inactive('un-modulo-apagado')->uninstalled('Reservas');

        $this->page($this->generate($this->report('2026')))
            ->assertSee('Falta 1 actividad cuya asistencia no se conoce.')
            ->assertSee('Al menos 4')
            ->assertSee('Hay 1 asistencia de alguien sin cuenta.')
            ->assertSee('Sin datos')
            ->assertSee('Al generarla quedaba 1 actividad por celebrar')
            ->assertSee('Regenérala cuando se hayan celebrado.')
            ->assertSee('No se ha podido leer: Torneos')
            ->assertDontSee('que no suma')
            ->assertSee('Módulos que no estaban en marcha al generarla: un-modulo-apagado')
            ->assertSee('Módulos desinstalados: Reservas')
            ->assertSeeInOrder(['Al inicio', '10', 'Altas', '3', 'Bajas', '2', 'Al cierre', '11', 'El 15/06/2026'])
            ->assertSee('De 14 a 30 años: 4')
            ->assertSee('Hasta 13 años: 1')
            ->assertSee('31 años o más: 5')
            ->assertSee('Sin fecha de nacimiento: 1');
    }

    public function test_what_the_modules_that_do_not_run_already_gave_is_said_to_stay(): void
    {
        $this->web->unavailable('un-modulo-caido')->inactive('un-modulo-apagado')->uninstalled('Reservas');

        $this->page($this->generate($this->report('2026')))
            ->assertSee('Al generarla no respondían estos módulos: un-modulo-caido')
            ->assertSee('Puede faltar lo que registran. Avisa a la administración de la web.')
            ->assertSee('Las actividades suyas que ya hubiera en la memoria se quedan como estaban. Si registraron algo más en este periodo, falta. Si alguno tenía cifras de vida interna, ya no salen.')
            ->assertDontSee('no se han contado')
            ->assertDontSee('no se cuenta.');
    }

    public function test_an_event_that_may_count_somebody_twice_says_so(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, unidentified: 10)]);
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('g', unidentified: 4, eventId: self::EVENT),
            $this->webGame('loose', 'Suelta', unidentified: 4),
        ]);
        $report = $this->generate($this->report('2026'));

        $this->page($report)
            ->assertSee('Al menos 4')
            ->assertSee('Junta asistencia comprobada e inscripciones confirmadas.');
        $this->activities($report)
            ->assertSee('puede contar a alguien más de una vez')
            ->set('activeTab', 'games')
            ->assertDontSee('puede contar a alguien más de una vez');
    }

    public function test_an_event_without_registrations_does_not_say_that_nobody_came_while_modules_are_off(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT)])->inactive('game-tables');

        $this->activities($this->generate($this->report('2026')))
            ->assertSee('No consta nadie apuntado, pero hay módulos que no están en marcha')
            ->assertDontSee('Nadie se apuntó por la web');
    }

    public function test_the_attendances_of_players_without_an_account_are_told_apart(): void
    {
        $this->web->read('game-tables.campaign_session', 'Sesiones', [$this->webSession('s1', 'Uno', [$this->account()], new ActivityCampaignDTO('c1', 'La Marca del Este'), guests: 1, unidentified: 2)]);

        $this->activities($this->generate($this->report('2026')))
            ->set('activeTab', 'campaigns')
            ->assertSee('1 sesión · 4 jugadores (con cuenta: 0 socios, 1 no socios) · 1 asistencia de alguien sin cuenta · 2 asistencias de personas que no se pueden identificar');
    }

    public function test_what_is_not_known_is_never_written_as_a_zero(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT)]);
        $report = $this->generate($this->report('2026'));

        $this->page($report)->assertSeeInOrder(['Asistencias', 'No se sabe', 'Socios', 'No se sabe', 'Personas distintas', 'No se sabe', 'Voluntarios distintos', 'No se sabe', 'Al cierre', 'No se sabe']);
        $this->activities($report)
            ->assertSee('Nadie se apuntó por la web, así que no se sabe cuánta gente asistió.')
            ->assertTableColumnFormattedStateSet('attendees', 'No se sabe', $this->stored($report, self::EVENT));
    }

    public function test_a_changed_period_is_said(): void
    {
        $report = $this->generate($this->report('2026'));
        $report->forceFill(['ends_on' => '2026-06-30'])->save();

        $this->page($report)->assertSee('El periodo ha cambiado desde la última vez que se generó')->assertSee('01/01/2026 – 31/12/2026');
    }

    public function test_the_activities_are_read_by_section_with_their_notices(): void
    {
        $campaign = new ActivityCampaignDTO('c1', 'La Marca del Este');
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, 'Jornadas <b>', [$this->account()])]);
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('inside', 'De las jornadas', [$this->account()], eventId: self::EVENT),
            $this->webGame('loose', 'Suelta', [$this->account()], unidentified: 1),
            $this->webGame('goes', 'Cancelada', [$this->account()]),
        ]);
        $this->web->read('game-tables.campaign_session', 'Sesiones', [$this->webSession('s1', 'Sesión uno', [$this->account()], $campaign)]);
        $report = $this->generate($this->report('2026'));
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('inside', 'De las jornadas', [$this->account()], eventId: self::EVENT),
            $this->webGame('loose', 'Suelta', [$this->account()], unidentified: 1),
        ]);
        $report = $this->generate($report);

        $this->page($report)->assertSee('Hay 1 más que no suma.');
        $this->activities($report)
            ->assertCanSeeTableRecords([$this->stored($report, self::EVENT)])
            ->assertCountTableRecords(1)
            ->assertSee('Jornadas <b>')
            ->assertDontSeeHtml('Jornadas <b>')
            ->assertSee('Local · Abierta · Gratuita')
            ->assertSee('Incluye 1 partida')
            ->assertSee('Son inscripciones confirmadas, no asistencia comprobada.')
            ->set('activeTab', 'games')
            ->assertCountTableRecords(1)
            ->assertSee('De 1 persona no se sabe si era socia.')
            ->set('activeTab', 'campaigns')
            ->assertSee('La Marca del Este')
            ->assertSee('1 sesión · 1 jugador (con cuenta: 0 socios, 1 no socios)')
            ->set('activeTab', 'within')
            ->assertCanSeeTableRecords([$this->stored($report, 'inside')])
            ->assertCountTableRecords(1)
            ->set('activeTab', 'apart')
            ->assertCanSeeTableRecords([$this->stored($report, 'goes')])
            ->assertSee('La web ya no la da en este periodo');
    }

    public function test_volunteers_that_may_be_more_say_at_least(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT)]);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', directors: [$this->account()], eventId: self::EVENT)]);
        $report = $this->generate($this->report('2026'));
        $this->activities($report)->assertTableColumnFormattedStateSet('volunteers', '1', $this->stored($report, self::EVENT));

        $this->web->failed('game-tables.table', 'Partidas');
        $report = $this->generate($report);

        $this->activities($report)->assertTableColumnFormattedStateSet('volunteers', 'Al menos 1', $this->stored($report, self::EVENT));
    }

    /**
     * At 375, 768, 1024 and 1280 px: one menu headed by the details, and the rest from where it fits
     */
    public function test_the_table_of_activities_fits(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT)]);
        $table = $this->activities($this->generate($this->report('2026')))->instance()->getTable();

        $this->assertCount(1, $table->getRecordActions());
        $menu = array_first($table->getRecordActions());
        $this->assertInstanceOf(ActionGroup::class, $menu);
        $this->assertSame('rowDetails', array_key_first($menu->getFlatActions()));
        $this->assertSame(['title' => null, 'description' => null, 'starts_at' => 'md', 'attendees' => null, 'attendees_members' => 'xl', 'attendees_non_members' => 'xl', 'attendees_no_data' => '2xl', 'volunteers' => 'xl'], array_map(static fn ($column): ?string => $column->getVisibleFrom(), $table->getColumns()));
    }

    /**
     * @return Testable<ViewActivityReport>
     */
    private function page(ActivityReportModel $report): Testable
    {
        return Livewire::test(ViewActivityReport::class, ['record' => $report->getKey()]);
    }

    /**
     * @return Testable<ActivitiesRelationManager>
     */
    private function activities(ActivityReportModel $report): Testable
    {
        return Livewire::test(ActivitiesRelationManager::class, ['ownerRecord' => $report, 'pageClass' => ViewActivityReport::class]);
    }
}
