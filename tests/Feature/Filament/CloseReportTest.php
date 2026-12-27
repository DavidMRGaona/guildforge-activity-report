<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature\Filament;

use App\Application\PeriodActivities\DTOs\ActivityCampaignDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Modules\ActivityReport\Application\Services\ReportClosingServiceInterface;
use Modules\ActivityReport\Application\Services\ReportTextsServiceInterface;
use Modules\ActivityReport\Domain\Enums\GenerationProblem;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use Modules\ActivityReport\Domain\Texts\Signature;
use Modules\ActivityReport\Domain\Texts\TextSection;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ViewActivityReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\RelationManagers\ActivitiesRelationManager;
use Modules\ActivityReport\Filament\Support\ClosingActions;
use Modules\ActivityReport\Filament\Support\GenerateAction;
use Modules\ActivityReport\Filament\Support\ReviewActions;
use Modules\ActivityReport\Filament\Support\ReviewFilter;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\ActsWithReportPermissions;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Closing a report in the panel, reading it closed, and reopening it
 */
final class CloseReportTest extends ModuleTestCase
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

        $this->travelTo($this->at('2027-01-20 10:00'));
        $this->registerOnAdminPanel([ActivityReportResource::class]);
        $this->fakeWeb();
        $this->actingAs($this->userWith(ActivityReportPermissions::MANAGE));
    }

    public function test_it_is_closed_and_offers_nothing_to_change(): void
    {
        $report = $this->generated();
        $this->page($report)
            ->assertActionHidden(ClosingActions::REOPEN)
            ->mountAction(ClosingActions::CLOSE)
            ->assertMountedActionModalSee('Se queda como está ahora')
            ->assertMountedActionModalDontSee('Antes de cerrarla, revisa esto')
            ->assertMountedActionModalDontSee('para siempre')
            ->assertMountedActionModalDontSeeHtml('type="checkbox"')
            ->callMountedAction()
            ->assertNotified('Memoria cerrada')
            ->assertRedirect(ActivityReportResource::getUrl('view', ['record' => $report]));
        $this->assertSame(ReportStatus::Closed, $report->refresh()->status);

        $this->page($report)
            ->assertSee('Esta memoria está cerrada')
            ->assertSee('Se cerró el 20/01/2027 10:00.')
            ->assertActionHidden(GenerateAction::NAME)
            ->assertActionHidden('texts')
            ->assertActionHidden('edit')
            ->assertActionHidden(ClosingActions::CLOSE)
            ->assertActionVisible(ClosingActions::REOPEN);
        $rows = $this->activities($report)->set('activeTab', 'games')->assertActionHidden(TestAction::make(ReviewActions::ADD)->table());
        foreach ([ReviewActions::CORRECT, ReviewActions::HIDE] as $action) {
            $rows->assertActionHidden(TestAction::make($action)->table($this->stored($report, 'g')));
        }
    }

    public function test_one_that_has_to_be_generated_says_so_and_has_nothing_to_press(): void
    {
        $report = $this->report('2026');
        $this->page($report)->mountAction(ClosingActions::CLOSE)
            ->assertMountedActionModalSee(['Todavía no se puede cerrar', 'La memoria está sin generar.', 'Entendido'])
            ->assertMountedActionModalDontSee('Cancelar')
            ->assertMountedActionModalDontSeeHtml('type="submit"')
            // Called anyway, the service refuses
            ->callMountedAction()
            ->assertNotified('No se ha cerrado: antes hay que regenerarla');

        $report = $this->generated();
        $this->activities($report)->set('activeTab', 'games')->callAction(TestAction::make(ReviewActions::HIDE)->table($this->stored($report, 'g')));
        $this->page($report)->mountAction(ClosingActions::CLOSE)
            ->assertMountedActionModalSee('se quedarían en un mínimo más bajo que el real')
            ->assertMountedActionModalDontSeeHtml('type="submit"');

        $report = $this->generate($report);
        $report->forceFill(['ends_on' => '2026-11-30'])->save();
        $this->page($report)->mountAction(ClosingActions::CLOSE)->assertMountedActionModalSee('El periodo ha cambiado');

        $this->travelTo($this->at('2026-12-01 10:00'));
        $report->forceFill(['ends_on' => '2026-12-31'])->save();
        $this->generate($report);
        $this->travelTo($this->at('2027-02-01 10:00'));
        $this->page($report)->mountAction(ClosingActions::CLOSE)
            ->assertMountedActionModalSee('La última vez se generó el 01/12/2026 10:00, antes de que acabara el periodo')
            ->assertMountedActionModalDontSeeHtml('type="submit"');
        $this->assertSame(0, ActivityReportModel::query()->where('status', ReportStatus::Closed)->count());
    }

    /**
     * None of it stops the board, and all of it would stay
     */
    public function test_the_dialog_says_what_would_stay_as_it_is(): void
    {
        $this->travelTo($this->at('2026-06-15 10:00'));
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, 'Asamblea')]);
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('hidden', 'Oculta', [$this->account()]),
            $this->webGame('later', 'Por jugar', at: '2026-09-01 18:00'),
        ]);
        $report = $this->generate($this->report('2026'));
        $this->activities($report)->set('activeTab', 'games')->callAction(TestAction::make(ReviewActions::HIDE)->table($this->stored($report, 'hidden')));
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('later', 'Por jugar', at: '2026-09-01 18:00')])
            ->read('game-tables.campaign_session', 'Sesiones', [$this->webSession('hidden', 'Ahora es sesión', [$this->account()], new ActivityCampaignDTO('c1', 'La Marca del Este'))])
            ->failed('tournaments.tournament', 'Torneos')
            ->unavailable('tournaments');
        $report = $this->generate($report);
        $report->draft()->update(['members_unreadable' => true]);
        $report->forceFill(['generation_problem' => GenerationProblem::Failed])->save();

        $this->page($report)->mountAction(ClosingActions::CLOSE)
            ->assertMountedActionModalSee([
                'Antes de cerrarla, revisa esto',
                'La última generación no llegó a acabar.',
                'El periodo termina el 31/12/2026, y la memoria llega hasta el 15/06/2026 10:00, cuando se generó.',
                'Al generarla quedaba 1 actividad por celebrar.',
                'Vuelve a salir una actividad que habías ocultado o quitado de una edición: "Ahora es sesión".',
                'No se sabe cuánta gente asistió a una actividad: "Asamblea".',
                'La última vez no se pudo leer de la web: Torneos.',
                'Algún módulo de la web no respondía',
                'No se pudo leer bien el historial de socios',
                'Se borrará para siempre 1 actividad que la web ya no da',
                'No suma en la memoria.',
                'Oculta (14/03/2026 11:00)',
                'Alguna está oculta o fuera de una edición. Si se reabre la memoria y la web la vuelve a dar, entrará como nueva',
                'Lo que ahora sale como otro tipo de actividad sigue en la memoria con su fila nueva, sin lo que se escribió en la de antes.',
            ])
            // It would not stay so
            ->assertMountedActionModalDontSee('No se usa lo que escribiste')
            // It is told by the other row: nothing to keep
            ->assertMountedActionModalDontSee('Para conservar alguna')
            ->fillForm(['confirmation' => true])
            ->callMountedAction()
            ->assertNotified('Memoria cerrada');

        // Once closed there is nothing to do about them
        $this->page($report->refresh())->assertDontSee('Vuelve a salir')->assertDontSee('ya no se usa')->assertDontSee('No se ha podido generar');
        $this->activities($report)->set('activeTab', 'all')->assertSee('Ahora es sesión')->assertDontSee('La habías ocultado')->assertDontSee('ya no se usa.');
    }

    /**
     * It stays, within the event it is part of now
     */
    public function test_what_was_written_of_one_that_is_part_of_another_now_is_said(): void
    {
        $game = fn (?string $event): PeriodActivityDTO => $this->webGame('g', 'De las jornadas', [$this->account()], eventId: $event);
        $this->web->read('game-tables.table', 'Partidas', [$game(null)]);
        $report = $this->generate($this->report('2026'));
        $row = $this->stored($report, 'g');
        $this->activities($report)->set('activeTab', 'games')->callAction(TestAction::make(ReviewActions::CORRECT)->table($row), ['title' => 'Otra', 'editions' => ['external', 'members']])->assertHasNoErrors();
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$this->account()])]);
        $this->web->read('game-tables.table', 'Partidas', [$game(self::EVENT)]);

        $this->page($this->generate($report))->mountAction(ClosingActions::CLOSE)
            ->assertMountedActionModalSee('No se usa lo que escribiste de una actividad: "Otra".')
            ->assertMountedActionModalDontSee('para siempre');
    }

    /**
     * What the web no longer gives and nobody keeps goes with it, for good
     */
    public function test_what_closing_deletes_is_said_and_needs_the_box(): void
    {
        $games = [$this->webGame('stays', 'La de siempre', [$this->account()]), $this->webGame('kept', 'La que se mantiene', [$this->account()])];
        $this->web->read('game-tables.table', 'Partidas', [...$games, $this->webGame('one', 'Se fue', [$this->account()]), $this->webGame('two', '<b>También</b>', [$this->account()])]);
        $report = $this->generate($this->report('2026'));
        $this->web->read('game-tables.table', 'Partidas', [$games[0]]);
        $report = $this->generate($report);
        $keep = fn (string $id) => $this->activities($report)->set('activeTab', 'apart')->callAction(TestAction::make(ReviewActions::KEEP)->table($this->stored($report, $id)))->assertHasNoErrors();
        $keep('kept');
        $report = $this->generate($report);

        $page = $this->page($report)->mountAction(ClosingActions::CLOSE)
            ->assertMountedActionModalSee([
                'Se borrarán para siempre 2 actividades que la web ya no da',
                'No suman en la memoria.',
                'Se fue (14/03/2026 11:00)',
                '<b>También</b> (14/03/2026 11:00)',
                'Para conservar alguna, cancela y pulsa "Mantener en la memoria" en su fila.',
                'Entiendo que lo que se borra no se puede recuperar',
            ])
            ->assertMountedActionModalDontSee('La que se mantiene')
            ->assertMountedActionModalDontSee('otro tipo de actividad')
            ->assertMountedActionModalDontSee('fuera de una edición');
        foreach ([$page, $page->fillForm(['confirmation' => false])] as $without) {
            $without->callMountedAction()->assertHasFormErrors(['confirmation']);
            $this->assertSame([ReportStatus::Draft, 4], [$report->refresh()->status, $report->activities()->count()]);
        }

        $page->fillForm(['confirmation' => true])->callMountedAction()->assertNotified('Memoria cerrada');
        $this->assertSame([ReportStatus::Closed, 2], [$report->refresh()->status, $report->activities()->count()]);
        $this->page($report)->assertDontSee('que no suma');
        $this->activities($report)->set('activeTab', 'all')->assertCountTableRecords(2)->assertDontSee('Se fue');
    }

    /**
     * Nobody knows how many came, so no sum says that anything changed
     */
    public function test_letting_go_of_one_asks_for_another_generation_on_the_page_too(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, 'Asamblea')]);
        $report = $this->generate($this->report('2026'));
        $this->web->read('core.event', 'Eventos', []);
        $report = $this->generate($report);
        $act = fn (string $action, string $tab) => $this->activities($report)->set('activeTab', $tab)->callAction(TestAction::make($action)->table($this->stored($report, self::EVENT)))->assertHasNoErrors();
        $act(ReviewActions::KEEP, 'apart');
        $report = $this->generate($report);
        $this->page($report)->assertDontSee('Regenera la memoria para contar bien');

        $act(ReviewActions::LET_GO, 'events');
        $this->page($report)->assertSee('Regenera la memoria para contar bien')
            ->mountAction(ClosingActions::CLOSE)->assertMountedActionModalSee('Todavía no se puede cerrar');
    }

    /**
     * Whatever the order they came in, and across their kinds
     */
    public function test_the_ones_closing_deletes_are_named_from_the_first_to_the_last(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, 'La segunda', at: '2026-04-02 10:00')]);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('c', 'La tercera', at: '2026-05-01 10:00'), $this->webGame('a', 'La primera', at: '2026-03-01 10:00')]);
        $report = $this->generate($this->report('2026'));
        $this->web->read('core.event', 'Eventos', [])->read('game-tables.table', 'Partidas', []);

        $this->page($this->generate($report))->mountAction(ClosingActions::CLOSE)
            ->assertMountedActionModalSeeHtml('<li>La primera (01/03/2026 10:00)</li><li>La segunda (02/04/2026 10:00)</li><li>La tercera (01/05/2026 10:00)</li>');
    }

    public function test_every_one_that_closing_deletes_is_named(): void
    {
        $this->web->read('game-tables.table', 'Partidas', array_map(fn (int $number): PeriodActivityDTO => $this->webGame('g'.$number, 'Partida número '.$number.'.', at: sprintf('2026-03-%02d 11:00', $number)), range(1, 12)));
        $report = $this->generate($this->report('2026'));
        $this->web->read('game-tables.table', 'Partidas', []);

        $this->page($this->generate($report))->mountAction(ClosingActions::CLOSE)
            ->assertMountedActionModalSee(['Se borrarán para siempre 12 actividades', ...array_map(static fn (int $number): string => sprintf('Partida número %d. (%02d/03/2026 11:00)', $number, $number), range(1, 12))])
            ->assertMountedActionModalSeeHtml('aria-label="Actividades que se borran"');
    }

    /**
     * Out of one edition is kept out too, whichever it is
     */
    #[TestWith(['members'])]
    #[TestWith(['external'])]
    public function test_one_only_in_an_edition_that_goes_is_said_to_come_back_in_both(string $edition): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', 'Se fue', [$this->account()])]);
        $report = $this->generate($this->report('2026'));
        $this->activities($report)->set('activeTab', 'games')->callAction(TestAction::make(ReviewActions::CORRECT)->table($this->stored($report, 'g')), ['editions' => [$edition]])->assertHasNoErrors();
        $this->web->read('game-tables.table', 'Partidas', []);

        $this->page($this->generate($report))->mountAction(ClosingActions::CLOSE)->assertMountedActionModalSee('fuera de una edición');
    }

    /**
     * It cannot be closed, so nothing is going to be deleted nor asked
     */
    public function test_a_dialog_that_cannot_close_says_nothing_of_deleting(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', 'Se fue', [$this->account()]), $this->webGame('stays', 'La de siempre', [$this->account()])]);
        $report = $this->generate($this->report('2026'));
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('stays', 'La de siempre', [$this->account()])]);
        $report = $this->generate($report);
        $this->activities($report)->set('activeTab', 'games')->callAction(TestAction::make(ReviewActions::HIDE)->table($this->stored($report, 'stays')));

        $this->page($report)->mountAction(ClosingActions::CLOSE)
            ->assertMountedActionModalSee('se quedarían en un mínimo más bajo que el real')
            ->assertMountedActionModalDontSee('para siempre')
            ->assertMountedActionModalDontSee('Se fue')
            ->assertMountedActionModalDontSeeHtml('type="checkbox"');
    }

    /**
     * What could not be read again is not deleted, and its row does not say that it will be
     */
    public function test_one_that_could_not_be_checked_says_that_it_stays(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', 'Se fue', [$this->account()])]);
        $report = $this->generate($this->report('2026'));
        $this->web->read('game-tables.table', 'Partidas', []);
        $report = $this->generate($report);
        $this->web->failed('game-tables.table', 'Partidas');
        $report = $this->generate($report);

        $rows = fn () => $this->activities($report)->set('activeTab', 'apart')->assertSee('La web ya no la da en este periodo')->assertDontSee('se borra entera al cerrarla');
        $rows()->assertSee('No consta que se comprobara en la web la última vez, así que no se borra al cerrar la memoria.');
        $this->page($report)->mountAction(ClosingActions::CLOSE)->assertMountedActionModalDontSee('para siempre')->callMountedAction()->assertNotified('Memoria cerrada');
        $this->assertSame(1, $report->activities()->count());
        $report->refresh();
        $rows()->assertDontSee('No consta que se comprobara');
    }

    /**
     * Put off or left out by the period, it is not gone: nothing is said of deleting it or not
     */
    public function test_one_that_is_not_gone_says_nothing_of_being_checked(): void
    {
        $this->travelTo($this->at('2026-06-15 10:00'));
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('later', 'Aplazada', [$this->account()]), $this->webGame('out', 'Fuera de plazo', [$this->account()], at: '2026-05-20 18:00')]);
        $report = $this->generate($this->report('2026'));
        $report->forceFill(['starts_on' => '2026-06-01'])->save();
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('later', 'Aplazada', [$this->account()], at: '2026-09-01 18:00')]);
        $report = $this->generate($report);

        $this->activities($report)->set('activeTab', 'apart')
            ->assertSee('Se había aplazado')
            ->assertSee('Queda fuera del periodo de la memoria.')
            ->assertDontSee('No consta que se comprobara')
            ->assertDontSee('se borra entera al cerrarla');
    }

    /**
     * One closed by a version that deleted nothing stays as it was, and says nothing of what will not happen
     */
    public function test_one_that_was_closed_with_everything_stays_so(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', 'Se fue', [$this->account()])]);
        $report = $this->generate($this->report('2026'));
        $this->web->read('game-tables.table', 'Partidas', []);
        $report = $this->generate($report);
        $rows = fn () => $this->activities($report)->set('activeTab', 'apart')->assertSee('Se fue')->assertSee('La web ya no la da en este periodo');
        $rows()->assertSee('se borra entera al cerrarla');

        $report->forceFill(['status' => ReportStatus::Closed])->save();
        $rows()->assertDontSee('se borra entera al cerrarla');

        // Reopened, it is told and goes the next time
        $this->app->make(ReportClosingServiceInterface::class)->reopen($report->id);
        $report->refresh();
        $rows()->assertSee('se borra entera al cerrarla');
        $this->close($report);
        $this->assertSame(0, $report->activities()->count());
    }

    /**
     * Somebody let one go with the dialog open: nothing is deleted that it did not say
     */
    public function test_what_was_let_go_with_the_dialog_open_is_not_deleted(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', 'La que se mantiene', [$this->account()])]);
        $report = $this->generate($this->report('2026'));
        $this->web->read('game-tables.table', 'Partidas', []);
        $report = $this->generate($report);
        $row = fn (string $action) => $this->activities($report)->set('activeTab', $action === ReviewActions::KEEP ? 'apart' : 'games')->callAction(TestAction::make($action)->table($this->stored($report, 'g')))->assertHasNoErrors();
        $row(ReviewActions::KEEP);
        $report = $this->generate($report);

        $page = $this->page($report)->mountAction(ClosingActions::CLOSE)->assertMountedActionModalDontSee('para siempre');
        $row(ReviewActions::LET_GO);
        $page->fillForm(['confirmation' => true])->callMountedAction()->assertNotified('No se ha cerrado: la memoria ha cambiado');
        $this->assertSame([ReportStatus::Draft, 1], [$report->refresh()->status, $report->activities()->count()]);
    }

    /**
     * On its last day there is still something to do
     */
    public function test_the_last_day_of_the_period_is_not_over(): void
    {
        foreach ([['2026-12-31 23:30', true], ['2027-01-01 00:10', false]] as [$now, $isSaid]) {
            $this->travelTo($this->at($now));
            $page = $this->page($this->generated())->mountAction(ClosingActions::CLOSE)->assertMountedActionModalSee('Cerrar la memoria');
            $isSaid ? $page->assertMountedActionModalSee('El periodo termina el 31/12/2026') : $page->assertMountedActionModalDontSee('El periodo termina');
        }
    }

    public function test_many_names_are_cut_short(): void
    {
        $this->web->read('core.event', 'Eventos', array_map(fn (int $number): PeriodActivityDTO => $this->webEvent(sprintf('019b0000-0000-7000-8000-0000000000f%d', $number), 'Charla '.$number, at: "2026-03-0{$number} 10:00"), range(1, 7)));
        $report = $this->generate($this->report('2026'));

        $this->page($report)->mountAction(ClosingActions::CLOSE)
            ->assertMountedActionModalSee('a 7 actividades: "Charla 1", "Charla 2", "Charla 3", "Charla 4", "Charla 5" y 2 más.');
    }

    public function test_what_changed_while_the_dialog_was_open_is_not_closed(): void
    {
        $report = $this->generated();
        $page = $this->page($report)->mountAction(ClosingActions::CLOSE);
        $this->app->make(ReportTextsServiceInterface::class)->save($report->id, 0, new BoardTexts('Mientras tanto'));
        $page->callMountedAction()->assertNotified('No se ha cerrado: la memoria ha cambiado');
        $this->assertSame(ReportStatus::Draft, $report->refresh()->status);

        foreach ([[ReportStatus::Generating, 'No se ha cerrado: la memoria se está generando'], [ReportStatus::Closed, 'La memoria ya estaba cerrada']] as [$status, $text]) {
            $report->forceFill(['status' => ReportStatus::Draft])->save();
            $page = $this->page($report)->mountAction(ClosingActions::CLOSE);
            $report->forceFill(['status' => $status, 'generation_id' => $report->id, 'generation_requested_at' => now()])->save();
            $page->callMountedAction()->assertNotified($text);
            $this->assertSame($status, $report->refresh()->status);
        }
    }

    public function test_reopening_needs_the_box(): void
    {
        $report = $this->generated();
        $this->close($report);

        $this->page($report)->callAction(ClosingActions::REOPEN)->assertHasFormErrors(['confirmation']);
        $this->page($report)->callAction(ClosingActions::REOPEN, ['confirmation' => false])->assertHasFormErrors(['confirmation']);
        $this->assertSame(ReportStatus::Closed, $report->refresh()->status);

        $second = $this->page($report)->mountAction(ClosingActions::REOPEN);
        $this->page($report)->callAction(ClosingActions::REOPEN, ['confirmation' => true])->assertNotified('La memoria vuelve a ser un borrador');
        $this->assertSame(ReportStatus::Draft, $report->refresh()->status);
        $second->fillForm(['confirmation' => true])->callMountedAction()->assertNotified('La memoria ya estaba abierta');
        $this->page($report)->assertActionVisible('texts')->assertActionVisible(ClosingActions::CLOSE);
    }

    public function test_only_with_the_permission(): void
    {
        $report = $this->generated();
        $closing = $this->page($report)->mountAction(ClosingActions::CLOSE);
        $this->actingAs($this->userWith());
        $closing->call('callMountedAction')->assertForbidden();
        $this->assertSame(ReportStatus::Draft, $report->refresh()->status);

        $this->actingAs($this->userWith(ActivityReportPermissions::MANAGE));
        $this->close($report);
        $reopening = $this->page($report)->mountAction(ClosingActions::REOPEN)->fillForm(['confirmation' => true]);
        $this->actingAs($this->userWith());
        $reopening->call('callMountedAction')->assertForbidden();
        $this->assertSame(ReportStatus::Closed, $report->refresh()->status);
    }

    /**
     * Whatever the last generation could not read or had to warn about, a closed report tells it as what
     * happened: it asks nobody to do anything, nor speaks of today
     */
    public function test_a_closed_report_asks_for_nothing(): void
    {
        $report = $this->generated();
        $source = static fn (string $label, string $outcome, ?string $readAt): array => ['type' => 'a.'.strtolower($label), 'label' => $label, 'outcome' => $outcome, 'read_at' => $readAt];
        $everything = [
            'upcoming' => 2,
            'sources' => [$source('Uno', 'failed', null), $source('Dos', 'failed', '2026-06-15 10:00:00'), $source('Tres', 'missing', null), $source('Cuatro', 'missing', '2026-06-15 10:00:00')],
            'unavailable_modules' => ['Torneos'],
            'modules_unreadable' => true,
            'inactive_modules' => ['Foro'],
            'uninstalled_modules' => ['Encuestas'],
            'membership_unreadable' => true,
            'members_unreadable' => true,
        ];
        $drafts = [$everything, [...$everything, 'members_closing' => 5], ['membership_approximate' => true, 'members_approximate' => true]];
        foreach (MemberHistoryGap::cases() as $gap) {
            $drafts[] = ['members_gap' => $gap, 'membership_gaps' => [$gap->value]];
        }
        $asks = '/regen|genéra|vuelve a|avisa a|comprueba|repite|pulsa|todavía|ahora no/iu';

        $report->draft()->sole()->forceFill($everything)->save();
        $this->assertMatchesRegularExpression($asks, $this->text($this->page($report)));

        $report->forceFill(['status' => ReportStatus::Closed, 'generation_problem' => GenerationProblem::Failed])->save();
        foreach ($drafts as $draft) {
            $report->draft()->sole()->forceFill($draft)->save();
            $read = $this->text($this->page($report));
            $this->assertStringContainsString('Al generarla quedaban 2 actividades por celebrar', $read);
            $this->assertDoesNotMatchRegularExpression($asks, $read);
        }
    }

    /**
     * What is no longer said of any activity is not offered to look for
     */
    public function test_the_filters_of_a_closed_report_find_only_what_it_says(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', 'Oculta', [$this->account()])]);
        $report = $this->generate($this->report('2026'));
        $this->activities($report)->set('activeTab', 'games')->callAction(TestAction::make(ReviewActions::HIDE)->table($this->stored($report, 'g')));
        $this->web->read('game-tables.table', 'Partidas', [])
            ->read('game-tables.campaign_session', 'Sesiones', [$this->webSession('g', 'Ahora es sesión', [$this->account()], new ActivityCampaignDTO('c1', 'La Marca del Este'))]);
        $report = $this->generate($report);
        $session = $report->activities()->where('title', 'Ahora es sesión')->sole();
        $notices = fn () => $this->activities($report)->filterTable(ActivitiesRelationManager::FILTER, ReviewFilter::WithNotice->value);
        $unused = fn () => $this->activities($report)->filterTable(ActivitiesRelationManager::FILTER, ReviewFilter::Unused->value);

        $notices()->assertCanSeeTableRecords([$session]);
        $this->assertArrayHasKey(ReviewFilter::Unused->value, ReviewFilter::options());
        $unused()->assertCanNotSeeTableRecords([$session])->assertCountTableRecords(1);

        $this->close($report);
        $notices()->assertCanNotSeeTableRecords([$session]);
        // One that was already chosen when it was closed looks for nothing
        $this->activities($report)->set('activeTab', 'all')->filterTable(ActivitiesRelationManager::FILTER, ReviewFilter::Unused->value)->assertCanSeeTableRecords([$session]);
        $this->assertArrayNotHasKey(ReviewFilter::Unused->value, ReviewFilter::options(isFinal: true));
    }

    public function test_it_says_when_it_was_generated(): void
    {
        $this->page($this->generated())->assertSee('01/01/2026 – 31/12/2026. Generada el 20/01/2027 10:00.');
    }

    /**
     * The website, its modules and its members change, and years go by
     */
    public function test_a_closed_report_reads_the_same_whatever_changes_around_it(): void
    {
        $member = $this->account();
        $this->members->member($member);
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$member, $this->account()])]);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('in', 'De las jornadas', [$member], directors: [$member], eventId: self::EVENT), $this->webGame('g', players: [$member])]);
        $this->web->read('game-tables.campaign_session', 'Sesiones', [$this->webSession('s', 'Sesión uno', [$member], new ActivityCampaignDTO('c1', 'La Marca del Este'))]);
        $this->web->failed('tournaments.tournament', 'Torneos')->unavailable('core')->inactive('activity-report');
        $report = $this->generate($this->report('2026'));
        $this->app->make(ReportTextsServiceInterface::class)->save($report->id, 0, new BoardTexts('Un buen año', [new TextSection('Bajas', 'Dos')], new Signature(['Presidencia'], 'Madrid', $this->at('2027-01-15 00:00'))));
        $this->close($report);
        $before = $this->everythingRead($report);
        foreach (['Un buen año', 'La Marca del Este', 'Memoria de actividades', 'la propia web', 'Torneos'] as $text) {
            $this->assertStringContainsString($text, $before);
        }

        $this->fakeWeb();
        DB::table('events')->delete();
        ModuleModel::query()->where('name', 'activity-report')->update(['display_name' => 'Otro nombre']);
        $this->travel(3)->years();

        $this->assertSame($before, $this->everythingRead($report));
    }

    /**
     * The page and every section of its table, without what only the browser reads
     */
    private function everythingRead(ActivityReportModel $report): string
    {
        $read = $this->text($this->page($report->refresh()));
        foreach (['events', 'tournaments', 'campaigns', 'games', 'within', 'all'] as $tab) {
            $read .= "\n".$this->text($this->activities($report)->set('activeTab', $tab));
        }

        return $read;
    }

    /**
     * @param  Testable<covariant \Livewire\Component>  $page
     */
    private function text(Testable $page): string
    {
        $html = (string) preg_replace('#<(script|style)\b.*?</\1>#s', '', $page->html());

        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));
    }

    private function generated(): ActivityReportModel
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$this->account()])]);

        return $this->generate(ActivityReportModel::query()->first() ?? $this->report('2026'));
    }

    private function close(ActivityReportModel $report): void
    {
        $closing = $this->app->make(ReportClosingServiceInterface::class);
        $closing->close($report->id, $closing->prospect($report->id)->version);
        $report->refresh();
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
