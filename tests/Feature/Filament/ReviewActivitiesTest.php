<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature\Filament;

use App\Application\PeriodActivities\DTOs\ActivityAttendanceDTO;
use App\Application\PeriodActivities\DTOs\ActivityCampaignDTO;
use App\Application\PeriodActivities\DTOs\ActivityPeopleDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ViewActivityReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\RelationManagers\ActivitiesRelationManager;
use Modules\ActivityReport\Filament\Support\DraftTexts;
use Modules\ActivityReport\Filament\Support\ReviewActions;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportReviewModel;
use Modules\ActivityReport\Tests\Support\ActsWithReportPermissions;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The board going over the activities of a report in the panel
 */
final class ReviewActivitiesTest extends ModuleTestCase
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

    public function test_an_activity_is_corrected_with_what_the_web_says_next_to_it(): void
    {
        $report = $this->jornadas();
        $event = $this->stored($report, self::EVENT);

        $this->activities($report)
            ->mountAction(TestAction::make(ReviewActions::CORRECT)->table($event))
            ->assertMountedActionModalSee(['Jornadas', 'En la web: Local.', 'En la web: 2.', 'En la web: No se sabe.', 'En la web: Abierta.', 'En la web: gratis.'])
            ->assertSchemaStateSet(['title' => null, 'attendees' => null, 'editions' => ['external', 'members']])
            ->fillForm(['title' => 'Jornadas de primavera', 'attendees' => 85, 'volunteers' => 0, 'access' => PeriodActivityAccess::MembersOnly->value, 'non_member_price' => '5.50', 'description' => 'Con <b>merienda</b>'])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('Cambios guardados')
            ->assertDispatched(ActivitiesRelationManager::REVIEWED)
            ->assertSee('Jornadas de primavera')
            ->assertSee('nombre (en la web: Jornadas), asistentes (en la web: 2), voluntarios (en la web: No se sabe), quién podía ir (en la web: Abierta), precio para no socios (en la web: gratis)')
            ->assertTableColumnFormattedStateSet('attendees', '85', $event)
            ->assertTableColumnFormattedStateSet('attendees_members', 'No se sabe', $event)
            ->assertTableColumnFormattedStateSet('attendees_no_data', '85', $event)
            ->assertTableColumnFormattedStateSet('volunteers', '0', $event);

        $review = ActivityReportReviewModel::query()->sole();
        $this->assertSame([85, null, 0, 550, null, 'Con <b>merienda</b>'], [$review->attendees, $review->attendees_members, $review->volunteers, $review->non_member_price_cents, $review->member_price_cents, $review->description]);
        $this->assertSame(['Jornadas', 2], [$event->refresh()->title, $event->attendees]);

        // Opened again it has what was written, and emptied it goes back to the web
        $this->activities($report)
            ->mountAction(TestAction::make(ReviewActions::CORRECT)->table($event))
            ->assertSchemaStateSet(['title' => 'Jornadas de primavera', 'attendees' => 85, 'volunteers' => 0, 'non_member_price' => 5.5])
            ->fillForm(['title' => '', 'attendees' => '', 'volunteers' => '', 'access' => null, 'non_member_price' => ''])
            ->callMountedAction()
            ->assertTableColumnFormattedStateSet('title', 'Jornadas', $event)
            ->assertTableColumnFormattedStateSet('attendees', '2', $event)
            ->assertDontSee('Corregido:');
    }

    /**
     * What is written there would be nowhere, and nothing would say so
     */
    public function test_the_event_of_a_tournament_says_where_it_is_corrected(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$this->account()])]);
        $tournament = new PeriodActivityDTO('cup', PeriodActivityKind::Tournament, 'Copa', $this->at('2026-03-14 10:00'), null, ActivityAttendanceDTO::actual(new ActivityPeopleDTO([$this->account()])), null, eventId: self::EVENT);
        $this->web->read('tournaments.tournament', 'Torneos', [$tournament]);
        $report = $this->generate($this->report('2026'));
        $notice = 'Esta actividad sale en la memoria como su torneo';

        $this->activities($report)->set('activeTab', 'all')->mountAction(TestAction::make(ReviewActions::CORRECT)->table($this->stored($report, self::EVENT)))->assertMountedActionModalSee([$notice, 'los voluntarios, que cuentan como un mínimo para el torneo', 'se corrigen en la fila del torneo']);
        $this->activities($report)->set('activeTab', 'all')->mountAction(TestAction::make(ReviewActions::CORRECT)->table($this->stored($report, 'cup')))->assertMountedActionModalDontSee($notice);

        // With anything else in it, the event is told by itself
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g1', eventId: self::EVENT)]);
        $this->activities($this->generate($report))->set('activeTab', 'all')->mountAction(TestAction::make(ReviewActions::CORRECT)->table($this->stored($report, self::EVENT)))->assertMountedActionModalDontSee($notice);
    }

    public function test_the_counters_follow_every_change_at_once(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$this->account()])]);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g1', 'Uno', [$this->account()]), $this->webGame('g2', 'Dos', [$this->account()])]);
        $report = $this->generate($this->report('2026'));
        $counters = function (Testable $page): array {
            preg_match_all('#<button[^>]*class="[^"]*fi-tabs-item[^"]*".*?</button>#s', $page->html(), $tabs);

            return array_map(static fn (string $tab): string => trim((string) preg_replace('/\s+/', ' ', strip_tags($tab))), $tabs[0]);
        };

        $page = $this->activities($report)->set('activeTab', 'games');
        $this->assertSame(['Eventos 1', 'Torneos 0', 'Campañas 0', 'Partidas 2', 'Todas 3'], $counters($page));
        $page->callAction(TestAction::make(ReviewActions::HIDE)->table($this->stored($report, 'g1')));
        $this->assertSame(['Eventos 1', 'Torneos 0', 'Campañas 0', 'Partidas 1', 'Todas 3'], $counters($page));
        $page->callAction(TestAction::make(ReviewActions::ADD)->table(), $this->talk());
        $this->assertSame(['Eventos 2', 'Torneos 0', 'Campañas 0', 'Partidas 1', 'Todas 4'], $counters($page));
        $page->set('activeTab', 'events')->callAction(TestAction::make(ReviewActions::DELETE)->table($report->activities()->where('source', 'manual')->sole()), ['confirmation' => true]);
        $this->assertSame(['Eventos 1', 'Torneos 0', 'Campañas 0', 'Partidas 1', 'Todas 3'], $counters($page));
    }

    public function test_a_page_or_a_section_left_empty_gives_way_to_one_with_something(): void
    {
        $games = array_map(fn (int $number): PeriodActivityDTO => $this->webGame('g'.$number, 'Partida '.$number, [$this->account()], at: '2026-03-'.($number + 10).' 11:00'), range(1, 6));
        $this->web->read('game-tables.table', 'Partidas', $games);
        $report = $this->generate($this->report('2026'));
        $page = $this->activities($report)->set('activeTab', 'games')->set('tableRecordsPerPage', 5);
        $page->call('gotoPage', 2, $page->instance()->getTablePaginationPageName());
        $this->assertSame(['Partida 6'], $this->titles($page));

        $page->callAction(TestAction::make(ReviewActions::HIDE)->table($this->stored($report, 'g6')));
        $page->assertCountTableRecords(5)->assertSee('Partida 1')->assertSee('Partida 5');

        // The only one of its section is kept: the section goes, and the first one opens
        $this->web->read('game-tables.table', 'Partidas', array_slice($games, 1));
        $report = $this->generate($report);
        $this->activities($report)->set('activeTab', 'apart')->assertCountTableRecords(1)
            ->callAction(TestAction::make(ReviewActions::KEEP)->table($this->stored($report, 'g1')))
            ->assertSet('activeTab', 'events');
    }

    public function test_a_long_word_never_widens_the_table_and_nothing_written_is_html(): void
    {
        $report = $this->jornadas();
        $event = $this->stored($report, self::EVENT);
        $address = 'https://ejemplo.test/'.str_repeat('a', 200);
        $page = $this->activities($report)
            ->callAction(TestAction::make(ReviewActions::CORRECT)->table($event), ['title' => '<i>Título</i>', 'place' => $address.'<img src=x onerror=alert(1)>', 'description' => "Con <b>merienda</b>\nY rifa"]);

        $page->assertSee('<i>Título</i>')
            ->assertSee('Descripción: Con <b>merienda</b> Y rifa')
            ->assertDontSeeHtml('<i>Título')
            ->assertDontSeeHtml('<img src=x')
            ->assertDontSeeHtml('<b>merienda')
            ->assertSeeHtml('overflow-wrap: anywhere');

        $page->mountAction(TestAction::make('rowDetails')->table($event))
            ->assertMountedActionModalSee("Con <b>merienda</b>\nY rifa")
            ->assertMountedActionModalSee($address)
            ->assertMountedActionModalDontSeeHtml('<b>merienda')
            ->assertMountedActionModalSeeHtml('white-space: pre-line; overflow-wrap: anywhere');
    }

    public function test_a_description_alone_is_a_correction(): void
    {
        $report = $this->jornadas();
        $this->activities($report)->callAction(TestAction::make(ReviewActions::CORRECT)->table($this->stored($report, self::EVENT)), ['description' => 'Con merienda']);

        $this->activities($report)->filterTable('review', 'corrected')->assertCountTableRecords(1)->assertSee('Descripción: Con merienda');
    }

    public function test_figures_and_texts_have_a_limit(): void
    {
        $report = $this->jornadas();
        $event = $this->stored($report, self::EVENT);
        $fits = ['title' => str_repeat('á', 255), 'place' => str_repeat('á', 255), 'description' => str_repeat('á', 1000), 'attendees' => 1_000_000, 'volunteers' => 1_000_000, 'member_price' => '100000', 'non_member_price' => '0.05'];

        foreach (['title' => str_repeat('á', 256), 'place' => str_repeat('á', 256), 'description' => str_repeat('á', 1001), 'attendees' => 1_000_001, 'volunteers' => 1_000_001, 'member_price' => '100000.01', 'non_member_price' => '1.005'] as $field => $value) {
            $this->activities($report)->callAction(TestAction::make(ReviewActions::CORRECT)->table($event), [...$fits, $field => $value])->assertHasFormErrors([$field]);
        }
        $this->assertSame(0, ActivityReportReviewModel::query()->count());

        $this->activities($report)->callAction(TestAction::make(ReviewActions::CORRECT)->table($event), $fits)->assertHasNoFormErrors();
        $this->assertSame([10_000_000, 5], [ActivityReportReviewModel::query()->sole()->member_price_cents, ActivityReportReviewModel::query()->sole()->non_member_price_cents]);
    }

    public function test_what_goes_with_a_gone_event_says_so(): void
    {
        $report = $this->jornadas(withGame: true);
        $event = $this->stored($report, self::EVENT);
        $this->activities($report)->callAction(TestAction::make(ReviewActions::HIDE)->table($event));
        $this->web->read('core.event', 'Eventos', []);
        $report = $this->generate($report);
        $this->activities($report)->set('activeTab', 'all')->assertSee('Oculta con su evento, que ya no está en la web.');

        $this->page($report)->assertDontSee('Vuelve a salir');

        // The event is back and the game is no longer of it
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$this->account()])]);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('inside', 'De las <b>jornadas</b>', [$this->account()])]);
        $report = $this->generate($report);
        $page = $this->activities($report)->filterTable('review', 'with_notice')->assertSee('La habías ocultado o quitado de una edición');
        $this->page($report)->assertSee('Vuelve a salir 1 actividad que habías ocultado o quitado de una edición')->assertSee('"De las <b>jornadas</b>"');
        $page->callAction(TestAction::make(ReviewActions::HIDE)->table($this->stored($report, 'inside')))->assertDontSee('La habías ocultado');
        $this->page($report)->assertDontSee('Vuelve a salir');
    }

    public function test_a_hidden_game_that_is_a_session_now_is_told_on_the_page(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', 'Partida suelta', [$this->account()])]);
        $report = $this->generate($this->report('2026'));
        $this->activities($report)->set('activeTab', 'games')->callAction(TestAction::make(ReviewActions::HIDE)->table($this->stored($report, 'g')));
        $this->web->read('game-tables.table', 'Partidas', [])
            ->read('game-tables.campaign_session', 'Sesiones', [$this->webSession('g', 'Sesión uno', [$this->account()], new ActivityCampaignDTO('c1', 'La Marca del Este'))]);
        $report = $this->generate($report);

        $this->page($report)->assertSeeInOrder(['Vuelve a salir 1 actividad', '"Sesión uno"', 'Lo que escribiste de 1 actividad ya no se usa', '"Partida suelta"']);
    }

    public function test_only_for_members_with_a_gone_event_says_so(): void
    {
        $report = $this->jornadas(withGame: true);
        $this->activities($report)->callAction(TestAction::make(ReviewActions::CORRECT)->table($this->stored($report, self::EVENT)), ['editions' => ['members']]);
        $this->web->read('core.event', 'Eventos', []);
        $report = $this->generate($report);

        $this->activities($report)->set('activeTab', 'games')
            ->assertSee('Solo sale en la edición para socios.')
            ->assertSee('Es la edición que se eligió para su evento, que ya no está en la web.');
    }

    /**
     * Every action of every row asks who may: once per request is enough to draw them, never to write
     */
    public function test_who_may_write_is_asked_once_to_draw_and_again_to_write(): void
    {
        $this->web->read('game-tables.table', 'Partidas', array_map(fn (int $number): PeriodActivityDTO => $this->webGame('g'.$number, players: [$this->account()]), range(1, 8)));
        $report = $this->generate($this->report('2026'));
        $asked = 0;
        Gate::before(static function (UserModel $user, string $ability) use (&$asked): void {
            $asked++;
        });
        $this->activities($report)->set('activeTab', 'games');
        $withEight = $asked;
        ActivityReportActivityModel::query()->where('source_id', '!=', 'g1')->delete();
        $asked = 0;
        $this->activities($report)->set('activeTab', 'games');
        $this->assertSame($asked, $withEight);

        // Remembered as allowed, and no longer so when it is about to be written
        Gate::before(static fn (): ?bool => array_any(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), static fn (array $call): bool => ($call['class'] ?? null) === ReviewActions::class && $call['function'] === 'run') ? false : null);
        $this->activities($report)->set('activeTab', 'games')->call('mountAction', ReviewActions::HIDE, [], ['table' => true, 'recordKey' => $this->stored($report, 'g1')->id])->assertForbidden();
        $this->assertSame(0, ActivityReportReviewModel::query()->count());
    }

    public function test_the_split_has_to_add_up(): void
    {
        $report = $this->jornadas();
        $event = $this->stored($report, self::EVENT);

        foreach ([
            [['attendees' => 10, 'attendees_members' => 4], 'Escribe los tres datos del reparto'],
            [['attendees' => 10, 'attendees_members' => 4, 'attendees_non_members' => 4, 'attendees_no_data' => 1], 'tienen que sumar los asistentes'],
        ] as [$data, $why]) {
            $page = $this->activities($report)->callAction(TestAction::make(ReviewActions::CORRECT)->table($event), $data)->assertHasFormErrors(['attendees_no_data']);
            $this->assertStringContainsString($why, (string) json_encode($page->errors()->all(), JSON_UNESCAPED_UNICODE));
        }
        $this->activities($report)->callAction(TestAction::make(ReviewActions::CORRECT)->table($event), ['attendees_members' => 4, 'attendees_non_members' => 4, 'attendees_no_data' => 0])->assertHasFormErrors(['attendees']);
        $this->activities($report)->callAction(TestAction::make(ReviewActions::CORRECT)->table($event), ['attendees' => -1])->assertHasFormErrors(['attendees']);
        $this->activities($report)->callAction(TestAction::make(ReviewActions::CORRECT)->table($event), ['editions' => []])->assertHasFormErrors(['editions']);
        $this->assertSame(0, ActivityReportReviewModel::query()->count());

        $this->activities($report)->callAction(TestAction::make(ReviewActions::CORRECT)->table($event), ['attendees' => 10, 'attendees_members' => 6, 'attendees_non_members' => 4, 'attendees_no_data' => 0])->assertHasNoFormErrors();
        $this->page($report)->assertSeeInOrder(['Asistencias', '10', 'Socios', '6', 'No socios', '4']);
    }

    public function test_the_second_person_is_told_and_does_not_write_over_the_first(): void
    {
        $report = $this->jornadas();
        $event = $this->stored($report, self::EVENT);
        $second = $this->activities($report)->mountAction(TestAction::make(ReviewActions::CORRECT)->table($event));

        $this->activities($report)->callAction(TestAction::make(ReviewActions::CORRECT)->table($event), ['title' => 'De la primera']);
        $second->fillForm(['title' => 'De la segunda'])
            ->callMountedAction()
            ->assertNotified('No se ha guardado: la actividad ha cambiado')
            // What was written is still there to be copied
            ->assertActionMounted(TestAction::make(ReviewActions::CORRECT)->table($event))
            ->assertSchemaStateSet(['title' => 'De la segunda']);

        $this->assertSame('De la primera', ActivityReportReviewModel::query()->sole()->title);
    }

    public function test_a_report_that_started_to_be_generated_meanwhile_says_so(): void
    {
        $report = $this->jornadas();
        $event = $this->stored($report, self::EVENT);

        foreach ([[ReportStatus::Generating, 'No se ha guardado: la memoria se está generando'], [ReportStatus::Closed, 'No se ha guardado: la memoria está cerrada']] as [$status, $text]) {
            $page = $this->activities($report->refresh())->mountAction(TestAction::make(ReviewActions::CORRECT)->table($event))->fillForm(['title' => 'Otra']);
            $stale = $this->activities($report);
            DB::table('activity_report_reports')->update(['status' => $status->value, 'generation_id' => $event->id, 'generation_requested_at' => now()]);

            $page->callMountedAction()->assertNotified($text);
            $stale->call('mountAction', ReviewActions::HIDE, [], ['table' => true, 'recordKey' => $event->id])->assertNotified($text);
            $this->activities($report->refresh())
                ->assertActionHidden(TestAction::make(ReviewActions::CORRECT)->table($event))
                ->assertActionHidden(TestAction::make(ReviewActions::ADD)->table());
            DB::table('activity_report_reports')->update(['status' => ReportStatus::Draft->value]);
        }
        $this->assertSame(0, ActivityReportReviewModel::query()->count());
    }

    public function test_only_with_the_permission_checked_on_the_server_too(): void
    {
        $report = $this->jornadas();
        $event = $this->stored($report, self::EVENT);
        $page = $this->activities($report)->mountAction(TestAction::make(ReviewActions::CORRECT)->table($event))->fillForm(['title' => 'Otra']);
        $adding = $this->activities($report)->mountAction(TestAction::make(ReviewActions::ADD)->table())->fillForm($this->talk());

        $this->actingAs($this->userWith());
        $page->call('callMountedAction')->assertForbidden();
        $adding->call('callMountedAction')->assertForbidden();

        $this->assertSame([0, 1], [ActivityReportReviewModel::query()->count(), ActivityReportActivityModel::query()->count()]);
    }

    public function test_an_activity_is_added_changed_and_deleted_by_hand(): void
    {
        $report = $this->jornadas();
        $this->activities($report)
            ->callAction(TestAction::make(ReviewActions::ADD)->table(), $this->talk())
            ->assertHasNoFormErrors()
            ->assertNotified('Actividad añadida')
            ->assertCountTableRecords(2)
            ->assertSee('Añadida a mano.');
        $talk = $report->activities()->where('source', 'manual')->sole();
        // Written as people read it, kept as an instant
        $this->assertSame('2026-03-20 18:00', $talk->starts_at->setTimezone('Europe/Madrid')->format('Y-m-d H:i'));

        $page = $this->activities($report);
        $page->assertActionHidden(TestAction::make(ReviewActions::CORRECT)->table($talk))
            ->mountAction(TestAction::make(ReviewActions::CHANGE)->table($talk))
            ->assertSchemaStateSet(['title' => 'Mesa redonda', 'attendees' => 20, 'attendees_members' => null, 'member_price' => 3])
            ->fillForm(['title' => 'Charla', 'attendees_members' => 5, 'attendees_non_members' => 15, 'attendees_no_data' => 0])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertTableColumnFormattedStateSet('attendees_members', '5', $talk);
        $this->assertSame(['Charla', '2026-03-20 18:00'], [$talk->refresh()->title, $talk->starts_at->setTimezone('Europe/Madrid')->format('Y-m-d H:i')]);

        $this->activities($report)
            ->assertActionHidden(TestAction::make(ReviewActions::DELETE)->table($this->stored($report, self::EVENT)))
            ->callAction(TestAction::make(ReviewActions::DELETE)->table($talk))
            ->assertHasFormErrors(['confirmation']);
        $this->assertModelExists($talk);
        $this->activities($report)
            ->callAction(TestAction::make(ReviewActions::DELETE)->table($talk), ['confirmation' => true])
            ->assertNotified('Actividad borrada');
        $this->assertModelMissing($talk);
    }

    public function test_one_by_hand_out_of_the_period_or_still_to_come_is_refused_on_its_field(): void
    {
        $report = $this->jornadas();

        foreach ([[['starts_at' => '2025-12-31 18:00:00'], 'starts_at'], [['starts_at' => '2026-06-20 18:00:00'], 'starts_at'], [['ends_at' => '2026-03-20 10:00:00'], 'ends_at'], [['title' => ''], 'title'], [['kind' => null], 'kind']] as [$data, $field]) {
            $this->activities($report)->callAction(TestAction::make(ReviewActions::ADD)->table(), [...$this->talk(), ...$data])->assertHasFormErrors([$field]);
        }
        $this->assertSame(1, $report->activities()->count());
    }

    public function test_hiding_and_showing_again(): void
    {
        $report = $this->jornadas(withGame: true);
        $event = $this->stored($report, self::EVENT);
        $page = $this->activities($report)
            ->assertActionHidden(TestAction::make(ReviewActions::SHOW)->table($event))
            ->callAction(TestAction::make(ReviewActions::HIDE)->table($event))
            ->assertNotified('Actividad oculta')
            ->assertCountTableRecords(0)
            ->set('activeTab', 'all')
            ->assertCountTableRecords(2)
            ->assertSee('Oculta: no sale en ninguna edición.')
            ->assertSee('Oculta con la actividad de la que forma parte.');
        $this->page($report)->assertSee('Hay 2 ocultas.')->assertSee('Regenera la memoria para contar bien a las personas distintas');

        $page->callAction(TestAction::make(ReviewActions::SHOW)->table($event))->assertNotified('La actividad vuelve a mostrarse');
        $this->page($report)->assertDontSee('ocultas')->assertDontSee('Regenera la memoria para contar bien');
    }

    public function test_each_edition_has_its_summary_once_they_differ(): void
    {
        $report = $this->jornadas();
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$this->account()])]);
        $report = $this->generate($report);
        $this->page($report)->assertSee('Resumen')->assertDontSee('Resumen para socios');

        $this->activities($report)
            ->set('activeTab', 'games')
            ->callAction(TestAction::make(ReviewActions::CORRECT)->table($this->stored($report, 'g')), ['editions' => ['members']])
            ->assertSee('Solo sale en la edición para socios.');

        $this->page($report)->assertSeeInOrder(['Resumen para entidades externas', 'Asistencias', '2', 'Resumen para socios', 'Asistencias', '3']);
    }

    public function test_what_the_web_no_longer_gives_is_kept_or_taken_out_of_sight(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g1', 'Uno', [$this->account()]), $this->webGame('g2', 'Dos', [$this->account()])]);
        $report = $this->generate($this->report('2026'));
        $this->web->read('game-tables.table', 'Partidas', []);
        $report = $this->generate($report);
        [$one, $two] = [$this->stored($report, 'g1'), $this->stored($report, 'g2')];

        $page = $this->activities($report)->set('activeTab', 'apart')->assertCountTableRecords(2)
            ->callAction(TestAction::make(ReviewActions::KEEP)->table($one))
            ->assertNotified('La actividad se mantiene en la memoria')
            ->callAction(TestAction::make(ReviewActions::HIDE)->table($two))
            ->set('activeTab', 'games')
            ->assertCanSeeTableRecords([$one])
            ->assertSee('se mantiene con lo último que se supo')
            ->assertDontSee('La web ya no la da en este periodo: se canceló');
        $this->page($report)->assertSeeInOrder(['Actividades', '1', 'Hay 1 oculta.', 'Asistencias', '1']);

        $page->callAction(TestAction::make(ReviewActions::LET_GO)->table($one))->set('activeTab', 'apart')->assertCanSeeTableRecords([$one]);
    }

    /**
     * What is erased is said before it is, and where it can be written again
     */
    public function test_the_place_of_what_the_web_no_longer_gives_can_be_written_by_hand(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', 'Uno', [$this->account()], place: 'Casa de Ana'), $this->webGame('here', 'Dos', [$this->account()])]);
        $report = $this->generate($this->report('2026'));
        $this->activities($report)->set('activeTab', 'games')->assertSee('Casa de Ana')->assertDontSee('se borra entera al cerrarla');
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('here', 'Dos', [$this->account()])]);
        $report = $this->generate($report);
        $gone = $this->stored($report, 'g');

        $page = $this->activities($report)->set('activeTab', 'apart')
            ->assertSee('El lugar que daba la web se borra al generar la memoria. Si no la mantienes, la actividad se borra entera al cerrarla.')
            ->assertDontSee('Casa de Ana')
            ->callAction(TestAction::make(ReviewActions::KEEP)->table($gone))
            ->assertNotified(Notification::make()->success()->title('La actividad se mantiene en la memoria')->body(DraftTexts::text('activities.actions.keep_help')))
            ->set('activeTab', 'games')
            ->assertDontSee('se borra entera al cerrarla');
        $this->assertStringContainsString('No lleva el lugar que daba la web, que se borra al generar la memoria. Si hace falta, escríbelo en "Corregir".', DraftTexts::text('activities.actions.keep_help'));

        $page->mountAction(TestAction::make(ReviewActions::CORRECT)->table($gone))
            ->assertMountedActionModalSee('La web ya no da esta actividad, así que no se guarda dónde fue.')
            ->fillForm(['place' => 'El local'])->callMountedAction()->assertHasNoErrors()
            ->assertSee('El local');
        // Of one the web gives without a place it says nothing of the kind
        $page->mountAction(TestAction::make(ReviewActions::CORRECT)->table($this->stored($report, 'here')))
            ->assertMountedActionModalSee('En la web: No se sabe.')
            ->assertMountedActionModalDontSee('no se guarda dónde fue');

        // One that was kept already when it went again still has it
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', 'Uno', [$this->account()], place: 'Ludoteca')]);
        $report = $this->generate($report);
        $this->web->read('game-tables.table', 'Partidas', []);
        $report = $this->generate($report);
        $this->activities($report)->set('activeTab', 'games')->mountAction(TestAction::make(ReviewActions::CORRECT)->table($gone->refresh()))
            ->assertMountedActionModalSee('En la web: Ludoteca.')
            ->assertMountedActionModalDontSee('no se guarda dónde fue');
    }

    public function test_the_filters_look_among_all_of_them(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$this->account()])]);
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('fine', 'Sin nada', [$this->account()]),
            $this->webGame('fixed', 'Corregida', [$this->account()]),
            $this->webGame('gone-soon', 'Oculta', [$this->account()]),
        ]);
        $report = $this->generate($this->report('2026'));
        $this->activities($report)
            ->set('activeTab', 'games')
            ->callAction(TestAction::make(ReviewActions::CORRECT)->table($this->stored($report, 'fixed')), ['place' => 'Biblioteca'])
            ->callAction(TestAction::make(ReviewActions::HIDE)->table($this->stored($report, 'gone-soon')))
            ->callAction(TestAction::make(ReviewActions::ADD)->table(), [...$this->talk(), 'attendees_members' => 20, 'attendees_non_members' => 0, 'attendees_no_data' => 0]);

        foreach (['with_notice' => ['Jornadas'], 'corrected' => ['Corregida'], 'by_hand' => ['Mesa redonda'], 'hidden' => ['Oculta'], 'unused' => []] as $filter => $titles) {
            $page = $this->activities($report)->filterTable('review', $filter);
            $this->assertSame('all', $page->get('activeTab'), $filter);
            $this->assertSame($titles, $this->titles($page), $filter);
        }
    }

    public function test_corrections_left_behind_are_told_and_can_be_seen(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', 'Partida suelta', [$this->account()])]);
        $report = $this->generate($this->report('2026'));
        $this->activities($report)->set('activeTab', 'games')->callAction(TestAction::make(ReviewActions::CORRECT)->table($this->stored($report, 'g')), ['title' => 'La buena', 'attendees' => 9]);
        $this->web->read('game-tables.table', 'Partidas', [])
            ->read('game-tables.campaign_session', 'Sesiones', [$this->webSession('g', 'Sesión uno', [$this->account()], new ActivityCampaignDTO('c1', 'La Marca del Este'))]);
        $report = $this->generate($report);

        $this->page($report)->assertSee('Lo que escribiste de 1 actividad ya no se usa')->assertSee('"La buena"');
        $this->activities($report)->filterTable('review', 'unused')
            ->assertCountTableRecords(1)
            ->assertSee('asistentes (en la web: 1)')
            ->assertSee('Lo que escribiste de ella ya no se usa.')
            ->assertSee('Ahora sale en la memoria como otro tipo de actividad');
    }

    public function test_a_change_of_the_web_after_correcting_is_told_until_it_is_saved_again(): void
    {
        $report = $this->jornadas();
        $event = $this->stored($report, self::EVENT);
        $this->activities($report)->callAction(TestAction::make(ReviewActions::CORRECT)->table($event), ['attendees' => 85]);
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$this->account(), $this->account(), $this->account()])]);
        $report = $this->generate($report);

        $this->activities($report)
            ->assertSee('La web ha cambiado desde que lo corregiste: asistentes.')
            ->assertTableColumnFormattedStateSet('attendees', '85', $event)
            ->mountAction(TestAction::make(ReviewActions::CORRECT)->table($event))
            ->assertMountedActionModalSee('En la web: 3. Ha cambiado desde que lo corregiste.')
            ->callMountedAction()
            ->assertDontSee('La web ha cambiado');
    }

    public function test_the_search_finds_the_title_of_the_board_and_the_one_of_the_web(): void
    {
        $report = $this->jornadas();
        $event = $this->stored($report, self::EVENT);
        $this->activities($report)->callAction(TestAction::make(ReviewActions::CORRECT)->table($event), ['title' => 'Encuentro 100%']);

        foreach (['encuentro' => 1, 'jornadas' => 1, '100%' => 1, 'zzz' => 0] as $search => $found) {
            $this->activities($report)->searchTable($search)->assertCountTableRecords($found);
        }
    }

    public function test_only_looking_saves_nothing(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$this->account()])]);
        $report = $this->generate($this->jornadas());
        $target = $this->userWith(ActivityReportPermissions::MANAGE);
        $target->forceFill(['name' => 'Marta Ejemplo', 'display_name' => 'Marta'])->save();
        $this->actingAs($target);
        $this->app->make(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $target, ImpersonationMode::ReadOnly, 'log-id');
        $refusal = (string) __('filament.impersonation_read_only.refused', ['name' => 'Marta']);
        $event = $this->stored($report, self::EVENT);

        $this->activities($report)->callAction(TestAction::make(ReviewActions::CORRECT)->table($event), ['title' => 'Otra'])->assertNotified($refusal);
        $this->activities($report)->callAction(TestAction::make(ReviewActions::HIDE)->table($event))->assertNotified($refusal);
        $this->activities($report)->callAction(TestAction::make(ReviewActions::ADD)->table(), $this->talk())->assertNotified($refusal);
        // Looking is not refused
        $this->activities($report)->filterTable('review', 'with_notice')->set('activeTab', 'games')->assertNotNotified();

        $this->assertSame([0, 2], [ActivityReportReviewModel::query()->count(), $report->activities()->count()]);
    }

    /**
     * @param  Testable<ActivitiesRelationManager>  $page
     * @return list<string>
     */
    private function titles(Testable $page): array
    {
        $shown = $page->instance()->getTableRecords();
        $this->assertIsIterable($shown);
        $titles = [];
        foreach ($shown as $record) {
            $this->assertInstanceOf(ActivityReportActivityModel::class, $record);
            $titles[] = $record->title;
        }

        return $titles;
    }

    private function jornadas(bool $withGame = false): ActivityReportModel
    {
        $player = $this->account();
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$player, $this->account()])]);
        if ($withGame) {
            $this->web->read('game-tables.table', 'Partidas', [$this->webGame('inside', 'De las jornadas', [$player], eventId: self::EVENT)]);
        }

        return $this->generate($this->report('2026'));
    }

    /**
     * @return array<string, mixed>
     */
    private function talk(): array
    {
        return ['kind' => 'event', 'title' => 'Mesa redonda', 'starts_at' => '2026-03-20 18:00:00', 'attendees' => 20, 'member_price' => 3];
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
