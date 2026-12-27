<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature\Filament;

use App\Application\Authorization\DTOs\MemberMovementDTO;
use App\Application\Authorization\DTOs\MembersByAgeDTO;
use App\Application\PeriodActivities\DTOs\ActivityAttendanceDTO;
use App\Application\PeriodActivities\DTOs\ActivityCampaignDTO;
use App\Application\PeriodActivities\DTOs\ActivityPeopleDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use App\Domain\Authorization\Exceptions\AssociationMemberHistoryUnavailableException;
use App\Domain\Authorization\ValueObjects\AgeBands;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\PeriodActivities\PeriodActivityKind;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Modules\ActivityReport\Application\DTOs\ActivityReviewDTO;
use Modules\ActivityReport\Application\Services\ActivityReviewServiceInterface;
use Modules\ActivityReport\Application\Services\ReportClosingServiceInterface;
use Modules\ActivityReport\Application\Services\ReportTextsServiceInterface;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Review\AttendanceCorrection;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use Modules\ActivityReport\Domain\Texts\Signature;
use Modules\ActivityReport\Domain\Texts\TextSection;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\PrintActivityReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ViewActivityReport;
use Modules\ActivityReport\Filament\Support\EditionSheet;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\ActsWithReportPermissions;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * An edition of a report on paper
 */
final class PrintActivityReportTest extends ModuleTestCase
{
    use ActsWithReportPermissions;
    use CreatesActivityReports;
    use GeneratesReports;
    use InteractsWithModulePanel;

    private const string EVENT = '01990000-0000-7000-8000-000000000001';

    private const string OTHER_EVENT = '01990000-0000-7000-8000-000000000002';

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    private UserModel $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([ActivityReportResource::class]);
        $this->fakeWeb();
        $this->travelTo($this->at('2027-01-10 12:00'));
        $this->viewer = $this->userWith(ActivityReportPermissions::MANAGE);
        $this->viewer->forceFill(['name' => 'Marta Cuenta', 'display_name' => 'Marta Pública'])->save();
        $this->actingAs($this->viewer);
    }

    public function test_it_says_everything_in_its_order(): void
    {
        $player = $this->account();
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, 'Jornadas de primavera', [$player], guests: 2)]);
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('g1', 'Mesa de las jornadas', [$player], eventId: self::EVENT),
            $this->webGame('g2', 'Mesa suelta', [$player], at: '2026-05-10 11:00'),
        ]);
        $report = $this->generated();
        $this->write($report, new BoardTexts('Un año intenso', [new TextSection('Valoración del año', 'Ha ido bien')], new Signature(['Presidencia', 'Secretaría'], 'Toledo', new DateTimeImmutable('2027-01-15'))));

        $page = $this->printed($report)->assertOk();

        $page->assertSeeInOrder([
            resolve(SiteBrandingServiceInterface::class)->siteName(),
            'Memoria de actividades 2026',
            'Del 1 de enero de 2026 al 31 de diciembre de 2026',
            'Un año intenso',
            'Resumen',
            'Asistencias',
            // The guests of the event may be nobody with an account, or may be
            'Al menos 2',
            'Socios a 31 de diciembre de 2026',
            'Eventos y jornadas',
            '14/03/2026',
            'De 10:00 a 18:00',
            'Jornadas de primavera',
            'Local · Abierta · Gratuita',
            'Incluye 1 partida',
            'Partidas sueltas',
            'mayo: 1',
            'Valoración del año',
            'Ha ido bien',
            'Notas',
            'En Toledo, a 15 de enero de 2027',
            'Presidencia',
            'Firma y nombre',
            'Secretaría',
        ]);
        // Only in the annex
        $page->assertDontSee('Mesa suelta')->assertDontSee('Mesa de las jornadas')->assertDontSee('Anexo:');
    }

    public function test_the_annex_has_every_activity_one_by_one(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, 'Jornadas', [$this->account()])]);
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('g1', 'Mesa de las jornadas', eventId: self::EVENT),
            $this->webGame('g2', 'Mesa suelta', at: '2026-05-10 11:00'),
        ]);

        $this->printed($this->generated(), annex: true)->assertOk()->assertSeeInOrder([
            'Anexo: todas las actividades',
            'Las que forman parte de un evento no se suman aparte.',
            'Jornadas',
            'Mesa de las jornadas',
            'Forma parte de &quot;Jornadas&quot;',
            'Mesa suelta',
        ], false);
    }

    public function test_a_tournament_and_its_event_are_one_line_of_the_annex(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, 'Fiesta de otoño', [$this->account()])]);
        $this->web->read('tournaments.tournament', 'Torneos', [$this->webTournament('cup', self::EVENT)]);

        $page = $this->printed($this->generated(), annex: true)->assertOk()->assertDontSee('no se suman aparte');
        // In its section and in the annex, always as the tournament
        $this->assertSame([2, 2], [substr_count((string) $page->getContent(), 'Es el torneo del evento &quot;Fiesta de otoño&quot;'), substr_count((string) $page->getContent(), 'Fiesta de otoño')]);
    }

    /**
     * Nowhere in what the browser gets, not only in what it shows
     */
    public function test_nothing_hidden_nor_of_the_other_edition_nor_of_the_draft_is_sent(): void
    {
        $this->web->read('core.event', 'Eventos', [
            $this->webEvent(self::EVENT, 'Nombre de la web', guests: 7919),
            $this->webEvent(self::OTHER_EVENT, 'Asamblea interna', guests: 3),
        ]);
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('hidden', 'Partida oculta', guests: 2),
            $this->webGame('inside', 'Dentro de la asamblea', eventId: self::OTHER_EVENT),
        ]);
        $this->web->failed('tournaments.tournament', 'Torneos del módulo');
        $this->web->inactive('un-modulo-apagado');
        $report = $this->generated();
        $this->correct($report, self::EVENT, new ActivityReviewDTO(new Corrections(title: 'Nombre de la junta', attendance: AttendanceCorrection::of(20)), true, true));
        $this->correct($report, self::OTHER_EVENT, new ActivityReviewDTO(new Corrections, false, true));
        $this->reviews()->hide($report->id, $this->stored($report, 'hidden')->id, $this->version($report, 'hidden'));
        $this->write($report, new BoardTexts(sections: [
            new TextSection('Solo para socios', 'Bajas del año', inExternal: false),
            new TextSection('Solo para fuera', 'Convenio firmado', inMembers: false),
        ]));

        foreach ([false, true] as $annex) {
            $external = $this->printed($report, annex: $annex)->assertOk()
                ->assertSee('Nombre de la junta')
                ->assertSee('Convenio firmado');
            $members = $this->printed($report, Edition::Members, $annex)->assertOk()
                ->assertSee('Asamblea interna')
                ->assertSee('Bajas del año')
                ->assertSee('Edición para socios');

            foreach (['Asamblea interna', 'Dentro de la asamblea', 'Solo para socios', 'Bajas del año', 'Edición para'] as $internal) {
                $external->assertDontSee($internal);
            }
            $members->assertDontSee('Convenio firmado');

            foreach ([$external, $members] as $page) {
                foreach (['Partida oculta', 'Nombre de la web', '7919', '7.919', 'Torneos del módulo', 'un-modulo-apagado', 'Regenera', 'en la web:', 'Oculta'] as $ofTheDraft) {
                    $page->assertDontSee($ofTheDraft);
                }
                $page->assertSee('puede faltar alguna actividad');
            }
        }
    }

    public function test_a_draft_says_it_is_one_and_a_closed_report_does_not(): void
    {
        $report = $this->generated();
        $this->printed($report)->assertSee('Borrador')->assertSeeHtml('class="draft-mark"');

        $report->forceFill(['status' => ReportStatus::Generating, 'generation_id' => Str::uuid7()->toString(), 'generation_requested_at' => now()])->save();
        $this->printed($report)->assertSee('Borrador');

        $report->forceFill(['status' => ReportStatus::Closed])->save();
        $this->printed($report)->assertOk()->assertDontSee('Borrador')->assertDontSeeHtml('class="draft-mark"');
    }

    public function test_one_generated_before_the_end_says_until_when_it_goes(): void
    {
        $this->printed($this->generated())->assertDontSee('Recoge las actividades');

        $this->travelTo($this->at('2026-06-15 12:30'));
        $this->printed($this->generated())->assertSee('Recoge las actividades registradas en la web hasta el 15/06/2026 12:30');
    }

    public function test_what_is_not_known_is_said(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT)]);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$this->account()], unidentified: 1)]);

        $page = $this->printed($this->generated())->assertOk();
        $page->assertSee('No se sabe')
            ->assertSee('Sin contar 1 actividad')
            ->assertSee('Sin datos')
            ->assertSee('personas de las que no se sabe si eran socias');
    }

    public function test_campaigns_members_and_dates_read_in_words(): void
    {
        [$ana, $luis] = [$this->account(), $this->account()];
        $this->members->member($ana);
        $campaign = new ActivityCampaignDTO('c', 'La Marca del Este');
        $this->web->read('game-tables.campaign_session', 'Sesiones', [
            $this->webSession('s1', 'Sesión 1', [$ana], $campaign, '2026-10-10 18:00'),
            $this->webSession('s2', 'Sesión 2', [$ana, $luis], $campaign, '2026-10-17 18:00'),
            $this->webSession('s3', 'Otra', [$ana], new ActivityCampaignDTO('d', 'Con invitados'), '2026-11-17 18:00', guests: 2),
            $this->webSession('s4', 'Otra más', [$ana], new ActivityCampaignDTO('d', 'Con invitados'), '2026-11-24 18:00', guests: 2),
        ]);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', at: '2026-10-31 23:30')]);
        $report = $this->generate($this->report('2026-2027', '2026-09-01', '2027-01-05'));
        $report->draft?->forceFill(['members_closing' => 1234, 'members_closing_day' => '2026-12-20', 'members_by_age' => [['from' => 0, 'to' => 13, 'count' => 4], ['from' => 14, 'to' => 30, 'count' => 230], ['from' => 31, 'to' => null, 'count' => 990]], 'members_without_age' => 10])->save();

        $this->printed($report)->assertOk()->assertSeeInOrder([
            'Socios a 20 de diciembre de 2026',
            '1.234',
            'Hasta 13 años: 4',
            'De 14 a 30 años: 230',
            '31 años o más: 990',
            'Sin fecha de nacimiento: 10',
            'La Marca del Este',
            'Socios: 1. No socios: 1.',
            'Con invitados',
            'Al menos 3',
            // Two years in one report
            'octubre 2026: 1',
        ]);
    }

    /**
     * The close is with the rest, so it adds up at a glance, and is not said twice
     */
    public function test_the_members_are_told_how_the_association_changed(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, 'Jornadas', [$this->account()])]);
        $report = $this->withMembers($this->movement());

        $page = $this->printed($report, Edition::Members)->assertOk();
        $page->assertSeeInOrder([
            'Resumen',
            'Voluntarios distintos',
            'Socios de la asociación',
            'Al inicio',
            '12.040',
            'Altas',
            '3.210',
            'Bajas',
            '1.016',
            'Al cierre',
            '14.234',
            'A 31 de diciembre de 2026',
            'De 14 a 30 años: 2.230',
            '31 años o más: 11.990',
            'Sin fecha de nacimiento: 10',
            'Eventos y jornadas',
        ]);
        $this->assertSame(1, substr_count((string) $page->getContent(), '14.234'));
        $page->assertDontSee('Socios a 31 de diciembre');
    }

    /**
     * The members are the ones of the day it was generated, so that is the day it says
     */
    public function test_the_members_of_one_generated_before_the_end_are_of_the_day_it_was(): void
    {
        $this->travelTo($this->at('2026-11-20 12:00'));

        $this->printed($this->withMembers($this->movement(closingDay: '2026-11-20')), Edition::Members)->assertOk()
            ->assertSeeInOrder(['Socios de la asociación', 'Al cierre', '14.234', 'A 20 de noviembre de 2026'])
            ->assertDontSee('A 31 de diciembre de 2026');
    }

    public function test_the_ages_have_their_heading_only_when_they_are_known(): void
    {
        $this->printed($this->withMembers($this->movement()), Edition::Members)->assertOk()
            ->assertSeeInOrder(['Al cierre', 'Por edades al cierre', 'De 14 a 30 años: 2.230']);

        $withoutAges = MemberMovementDTO::known(40, 10, 2, 48, MembershipDay::fromString('2026-12-31'), AssociationMemberCountSource::Role, true);
        $this->printed($this->withMembers($withoutAges), Edition::Members)->assertOk()
            ->assertSee('Al cierre')
            ->assertDontSee('Por edades');
    }

    /**
     * Neither in the HTML nor in what Livewire keeps of the page, which goes in it
     */
    public function test_nothing_of_how_the_members_changed_is_sent_in_the_external_edition(): void
    {
        $known = $this->withMembers($this->movement());
        $labels = ['Socios de la asociación', 'Al inicio', 'Altas', 'Bajas', 'Al cierre'];

        foreach ([false, true] as $annex) {
            $external = $this->printed($known, annex: $annex)->assertOk()->assertSee('Socios a 31 de diciembre de 2026')->assertSee('14.234')->assertSeeHtml('wire:snapshot');

            foreach ([...$labels, '12.040', '3.210', '1.016', 'opening', 'joined', 'movement'] as $internal) {
                $external->assertDontSee($internal);
            }
        }

        $unknown = $this->withMembers(MemberMovementDTO::closingOnly(48, MembershipDay::fromString('2026-12-31'), AssociationMemberCountSource::Role, true, MemberHistoryGap::UntraceableAccounts));
        $this->printed($unknown, Edition::Members)->assertSee('De alguna persona no se sabe');
        $external = $this->printed($unknown)->assertOk()->assertSee('48');

        foreach ([...$labels, 'De alguna persona no se sabe', 'untraceable'] as $internal) {
            $external->assertDontSee($internal);
        }
    }

    public function test_what_is_not_known_of_the_members_says_why_and_is_never_a_zero(): void
    {
        $onlyTheClose = $this->withMembers(MemberMovementDTO::closingOnly(48, MembershipDay::fromString('2026-12-31'), AssociationMemberCountSource::Register, true, MemberHistoryGap::BeforeHistory));
        $this->assertSame(['No se sabe', 'No se sabe', 'No se sabe', '48'], $this->memberFigures($onlyTheClose));
        $this->printed($onlyTheClose, Edition::Members)->assertSee('El historial de socios no está completo en este periodo.');

        foreach (MemberHistoryGap::cases() as $gap) {
            $unknown = $this->withMembers(MemberMovementDTO::unknown($gap));
            $this->assertSame(array_fill(0, 4, 'No se sabe'), $this->memberFigures($unknown), $gap->value);

            $why = EditionSheet::text('movement.unknown.'.$gap->value);
            $this->assertStringNotContainsString('messages.print', $why);
            // Whoever reads the paper has neither the panel nor its words, and reads it another day
            $this->assertDoesNotMatchRegularExpression('/\brol\b|configur|gener|\bhoy\b|cuenta/iu', $why);
            // Of the three or four figures at once, not under each
            $this->assertSame(1, substr_count((string) $this->printed($unknown, Edition::Members)->getContent(), e($why)), $gap->value);
        }
    }

    public function test_when_the_members_could_not_be_read_it_says_so_unless_there_were_figures(): void
    {
        $this->members->failure = AssociationMemberHistoryUnavailableException::historyUnreadable();
        $never = $this->generated();
        $this->assertSame(array_fill(0, 4, 'No se sabe'), $this->memberFigures($never));
        $this->printed($never, Edition::Members)->assertSee('El historial de socios no se pudo leer al preparar la memoria.');

        $this->members->failure = null;
        $kept = $this->withMembers($this->movement());
        $this->members->failure = AssociationMemberHistoryUnavailableException::historyUnreadable();
        $this->generate($kept);
        $this->assertSame(['12.040', '3.210', '1.016', '14.234'], $this->memberFigures($kept));
        $this->printed($kept, Edition::Members)->assertDontSee('no se pudo leer');
    }

    public function test_that_the_members_are_approximate_is_said_once_and_only_when_they_are(): void
    {
        $account = $this->account();
        $this->members->member($account);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$account])]);
        $said = fn (MemberMovementDTO $movement): int => substr_count((string) $this->printed($this->withMembers($movement), Edition::Members)->assertOk()->getContent(), 'aproximad');

        $this->assertSame(1, $said($this->movement()));

        $this->members->approximate = false;
        $this->assertSame(1, $said($this->movement()));
        $this->assertSame(0, $said($this->movement(approximate: false)));
        // There is no figure to say it of
        $this->assertSame(0, $said(MemberMovementDTO::unknown(MemberHistoryGap::BeforeHistory)));
    }

    /**
     * The figures were kept from the start, so nothing has to be generated again
     */
    public function test_a_report_that_was_already_closed_tells_it_too(): void
    {
        $report = $this->withMembers($this->movement());
        $report->forceFill(['status' => ReportStatus::Closed])->save();
        $this->members->failure = AssociationMemberHistoryUnavailableException::historyUnreadable();

        $this->assertSame(['12.040', '3.210', '1.016', '14.234'], $this->memberFigures($report));
    }

    public function test_without_any_activity_the_members_are_still_told(): void
    {
        $this->printed($this->withMembers($this->movement()), Edition::Members)->assertOk()
            ->assertSeeInOrder(['No consta ninguna actividad en este periodo.', 'Socios de la asociación', '12.040']);
    }

    public function test_an_event_that_ends_another_day_says_which(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, at: '2026-03-14 20:00')]);

        $this->printed($this->generated())->assertSeeInOrder(['14/03/2026', '20:00, hasta el 15/03/2026 a las 04:00']);
    }

    /**
     * A 0 would say that no member came
     */
    public function test_when_nobody_can_be_told_apart_there_is_no_zero_of_members(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', unidentified: 4)]);
        $html = (string) $this->printed($this->generated())->assertOk()->getContent();

        foreach (['Asistencias de socios', 'Asistencias de no socios'] as $label) {
            // In the summary and with the loose games
            $this->assertSame(2, preg_match_all('#<dt>'.$label.'</dt>\s*<dd class="value">No se sabe</dd>#', $html), $label);
        }
    }

    public function test_what_is_left_out_of_a_figure_is_said(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('g1', players: [$this->account()], directors: [$this->account()]),
            $this->webUnattended('g2', PeriodActivityKind::GameSession),
        ]);

        $html = (string) $this->printed($this->generated())->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, 'Sin contar 1 actividad de la que no se sabe cuánta gente asistió.'));
        $this->assertStringContainsString('En 2 partidas no consta.', $html);
        $this->assertStringContainsString('Sin contar 1 actividad de la que no se sabe.', $html);
    }

    public function test_figures_made_of_registrations_have_a_mark_wherever_they_are(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, 'Jornadas', [$this->account(), $this->account()])]);
        $this->web->read('game-tables.table', 'Partidas', [$this->webRegistered('g', PeriodActivityKind::GameSession)]);
        $this->web->read('game-tables.campaign_session', 'Sesiones', [$this->webRegistered('s', PeriodActivityKind::CampaignSession, new ActivityCampaignDTO('c', 'La Marca del Este'))]);

        $html = (string) preg_replace('/<!--.*?-->|\s+/', ' ', (string) $this->printed($this->generated())->assertOk()->getContent());

        $this->assertMatchesRegularExpression('#data-label="Asistentes">2\*</td>#', $html);
        $this->assertMatchesRegularExpression('#data-label="Jugadores distintos"> 1\* #', $html);
        $this->assertStringContainsString('<h2>Partidas sueltas*</h2>', $html);
        $this->assertStringContainsString('<p>* La cifra cuenta', $html);
    }

    public function test_the_mark_of_the_registrations_is_explained_only_when_it_is_there(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, 'Fiesta', [$this->account()])]);
        $this->web->read('tournaments.tournament', 'Torneos', [$this->webTournament('cup', self::EVENT)]);

        $this->printed($this->generated(), annex: true)->assertOk()->assertDontSee('inscripciones confirmadas');
    }

    public function test_volunteers_that_may_be_more_are_at_least(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, 'Jornadas', [$this->account()])]);
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('g1', directors: [$this->account(), $this->account(), $this->account()], eventId: self::EVENT),
            $this->webGame('g2', directors: [$this->account(), $this->account()], eventId: self::EVENT),
        ]);
        $report = $this->generated();
        $this->correct($report, 'g1', new ActivityReviewDTO(new Corrections(volunteers: 1)));

        $this->printed($report)->assertOk()->assertSeeHtml('data-label="Voluntarios">Al menos 2</td>');
    }

    public function test_the_volunteers_written_in_the_event_of_a_tournament_are_at_least_the_ones_of_the_tournament(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, 'Fiesta', [$this->account()])]);
        $this->web->read('tournaments.tournament', 'Torneos', [$this->webTournament('cup', self::EVENT)]);
        $report = $this->generated();
        $this->correct($report, self::EVENT, new ActivityReviewDTO(new Corrections(volunteers: 9)));

        $this->printed($report)->assertOk()->assertSeeHtml('data-label="Voluntarios">Al menos 9</td>');
    }

    public function test_a_tournament_within_an_event_is_part_of_it(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, 'Jornadas', [$this->account()])]);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', eventId: self::EVENT)]);
        $this->web->read('tournaments.tournament', 'Torneos', [$this->webTournament('cup', self::EVENT)]);

        $page = $this->printed($this->generated(), annex: true)->assertOk()->assertDontSee('Es el torneo del evento');
        $this->assertSame(2, substr_count((string) $page->getContent(), 'Forma parte de &quot;Jornadas&quot;'));
    }

    /**
     * The browser calls the PDF like the page, and keeps the name in it
     */
    public function test_the_file_of_the_external_edition_does_not_say_there_is_another(): void
    {
        $report = $this->generated();
        $this->printed($report)->assertSeeHtml('<title>Memoria de actividades 2026 - Borrador</title>');
        $this->printed($report, Edition::Members)->assertSeeHtml('<title>Memoria de actividades 2026 - Para socios - Borrador</title>');

        $report->forceFill(['status' => ReportStatus::Closed])->save();
        $this->printed($report)->assertSeeHtml('<title>Memoria de actividades 2026</title>');
    }

    public function test_the_edition_cannot_be_changed_from_the_browser_of_an_open_page(): void
    {
        $page = Livewire::test(PrintActivityReport::class, ['record' => $this->generated()->id]);

        foreach (['edition' => 'members', 'hasAnnex' => true, 'reportId' => Str::uuid7()->toString()] as $property => $value) {
            try {
                $page->set($property, $value);
                $this->fail("{$property} was changed");
            } catch (CannotUpdateLockedPropertyException $refused) {
                $this->assertSame($property, $refused->property);
            }
        }
    }

    /**
     * Each on its own, so the browser never leaves a line of one alone on a sheet
     */
    public function test_a_text_has_its_paragraphs_and_keeps_its_line_breaks(): void
    {
        $report = $this->generated();
        $this->write($report, new BoardTexts("Uno\nsigue\n\nDos", [new TextSection('Apartado', "Tres\n\nCuatro")]));

        $page = $this->printed($report)->assertOk();
        foreach (["Uno\nsigue", 'Dos', 'Tres', 'Cuatro'] as $paragraph) {
            $page->assertSeeHtml('<p class="written">'.$paragraph.'</p>');
        }
    }

    /**
     * What only a browser can tell is looked at by hand; this keeps the rules it depends on
     */
    public function test_the_rules_that_the_paper_depends_on_are_there(): void
    {
        $css = (string) $this->printed($this->generated())->getContent();

        // Repeated on every sheet, not only on the first
        $this->assertMatchesRegularExpression('/@media print \{.*\.draft-mark \{[^}]*position: fixed;/s', $css);
        // No figure is ever broken in two
        $this->assertMatchesRegularExpression('/\.number, \.told, \.value \{[^}]*overflow-wrap: normal;/s', $css);
        $this->assertMatchesRegularExpression('/\n\s+thead \{ display: table-header-group; \}/', $css);
        $this->assertMatchesRegularExpression('/\n\s+tr \{ break-inside: avoid; \}/', $css);
    }

    /**
     * A column for nobody would only raise questions
     */
    public function test_without_anybody_unknown_there_is_no_column_for_them(): void
    {
        $player = $this->account();
        $this->members->member($player);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$player], guests: 1)]);

        $this->printed($this->generated(), annex: true)->assertOk()
            ->assertSee('No socios')
            ->assertDontSee('Sin datos')
            ->assertDontSee('sin datos');
    }

    public function test_a_text_is_never_markup(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, '<img src=x onerror=alert(1)>')]);
        $report = $this->generated();
        $this->write($report, new BoardTexts('<script>alert(2)</script>', [new TextSection('<b>Uno</b>', '<b>Dos</b>')]));

        $this->printed($report, annex: true)->assertOk()
            ->assertDontSeeHtml('<img src=x')
            ->assertDontSeeHtml('<script>alert(2)')
            ->assertDontSeeHtml('<b>Uno')
            ->assertDontSeeHtml('<b>Dos')
            ->assertSee('<b>Dos</b>')
            ->assertSee('<script>alert(2)</script>');
    }

    public function test_only_who_manages_the_reports_opens_it_and_nobody_else_learns_if_it_exists(): void
    {
        $report = $this->generated();
        $unknown = Str::uuid7()->toString();

        $this->printedAt($unknown)->assertNotFound();
        $this->printedAt('no-es-un-id')->assertNotFound();

        $this->actingAs($this->userWith());
        $this->printed($report)->assertForbidden();
        $this->printedAt($unknown)->assertForbidden();
        $this->printedAt('no-es-un-id')->assertForbidden();

        // Without the panel's own middleware, which sends to sign in first
        auth()->logout();
        $this->printed($report)->assertForbidden();
    }

    public function test_the_permission_is_asked_for_again_while_it_is_open(): void
    {
        $page = Livewire::test(PrintActivityReport::class, ['record' => $this->generated()->id])->assertOk();

        $this->actingAs($this->userWith());
        $page->call('$refresh')->assertForbidden();
    }

    public function test_a_report_that_was_never_generated_is_not_printed(): void
    {
        $report = $this->report('2026');

        $this->printed($report)->assertNotFound();
        Livewire::test(ViewActivityReport::class, ['record' => $report->id])->assertActionHidden('print');
    }

    public function test_with_another_period_since_it_was_generated_it_is_not_printed_and_the_button_says_why(): void
    {
        $report = $this->generated();
        $report->forceFill(['fiscal_year' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31'])->save();

        $this->printed($report)->assertNotFound();
        Livewire::test(ViewActivityReport::class, ['record' => $report->id])
            ->assertActionVisible('print')
            ->assertActionDisabled('print')
            ->assertSeeHtml('El periodo ha cambiado desde la última vez que se generó. Regenera la memoria para imprimirla.');

        $this->generate($report);
        $this->printed($report)->assertOk()->assertSee('Memoria de actividades 2027');
        Livewire::test(ViewActivityReport::class, ['record' => $report->id])->assertActionEnabled('print');
    }

    public function test_it_is_opened_from_the_page_of_the_report_in_any_status(): void
    {
        $report = $this->generated();

        foreach ([ReportStatus::Draft, ReportStatus::Closed] as $status) {
            $report->forceFill(['status' => $status])->save();
            Livewire::test(ViewActivityReport::class, ['record' => $report->id])
                ->assertActionVisible('print')
                ->assertActionHasUrl('print', ActivityReportResource::getUrl('print', ['record' => $report]));
        }
    }

    public function test_an_edition_that_does_not_exist_is_the_external_one(): void
    {
        $report = $this->generated();
        $address = ActivityReportResource::getUrl('print', ['record' => $report]);

        foreach (['?edicion=nada', '?edicion[]=members', '?edicion='] as $query) {
            $this->get($address.$query)->assertOk()->assertDontSee('Edición para socios');
        }
    }

    public function test_while_only_looking_it_opens_and_says_so_without_a_name(): void
    {
        $report = $this->generated();
        resolve(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $this->viewer, ImpersonationMode::ReadOnly, 'log-id');

        Livewire::test(PrintActivityReport::class, ['record' => $report->id])
            ->assertOk()
            ->assertSee('Memoria de actividades 2026')
            ->assertSeeHtml('class="impersonation"')
            ->assertSee('Estás impersonando')
            ->assertDontSee('Marta');
    }

    public function test_without_an_impersonation_it_says_nothing_of_one(): void
    {
        $this->printed($this->generated())->assertOk()->assertDontSee('impersonando');
    }

    private function webTournament(string $id, string $eventId): PeriodActivityDTO
    {
        return $this->webActivity($id, PeriodActivityKind::Tournament, ActivityAttendanceDTO::actual(new ActivityPeopleDTO([$this->account()])), eventId: $eventId);
    }

    private function webRegistered(string $id, PeriodActivityKind $kind, ?ActivityCampaignDTO $campaign = null): PeriodActivityDTO
    {
        return $this->webActivity($id, $kind, ActivityAttendanceDTO::confirmedRegistrations(new ActivityPeopleDTO([$this->account()])), $campaign);
    }

    private function webUnattended(string $id, PeriodActivityKind $kind): PeriodActivityDTO
    {
        return $this->webActivity($id, $kind, ActivityAttendanceDTO::unknown());
    }

    private function webActivity(string $id, PeriodActivityKind $kind, ActivityAttendanceDTO $attendance, ?ActivityCampaignDTO $campaign = null, ?string $eventId = null): PeriodActivityDTO
    {
        return new PeriodActivityDTO(
            id: $id,
            kind: $kind,
            title: 'Actividad '.$id,
            startsAt: $this->at('2026-03-14 10:00'),
            endsAt: null,
            attendance: $attendance,
            volunteers: null,
            eventId: $eventId,
            campaign: $campaign,
        );
    }

    private function movement(bool $approximate = true, string $closingDay = '2026-12-31'): MemberMovementDTO
    {
        return MemberMovementDTO::known(12040, 3210, 1016, 14234, MembershipDay::fromString($closingDay), AssociationMemberCountSource::Register, $approximate, new MembersByAgeDTO(AgeBands::startingAt(0, 14, 31), [4, 2230, 11990], 10));
    }

    private function withMembers(MemberMovementDTO $movement): ActivityReportModel
    {
        $this->members->movement = $movement;

        return $this->generated();
    }

    /**
     * At the start, joined, left and at the close, as they are on the paper of the members
     *
     * @return list<string>
     */
    private function memberFigures(ActivityReportModel $report): array
    {
        $html = (string) $this->printed($report, Edition::Members)->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<h2>Socios de la asociación</h2>(.*?)</section>#s', $html, $section));
        preg_match_all('#<dd class="value">(.*?)</dd>#', $section[1], $values);

        return $values[1];
    }

    /**
     * What closing deletes was not on the paper, and what a deleted event kept out of it does not come in
     */
    public function test_closing_changes_nothing_of_the_paper_but_that_it_is_a_draft(): void
    {
        $player = $this->account();
        $ofHidden = $this->webGame('of-hidden', 'De las ocultas', [$player], eventId: self::OTHER_EVENT);
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$player]), $this->webEvent(self::OTHER_EVENT, 'Las ocultas', [$player])]);
        $this->web->read('game-tables.table', 'Partidas', [$ofHidden, $this->webGame('g', 'La de siempre', [$player], place: 'Local'), $this->webGame('gone', 'Se fue', [$player])]);
        $report = $this->generate($this->report('2026'));
        $this->reviews()->hide($report->id, $this->stored($report, self::OTHER_EVENT)->id, $this->version($report, self::OTHER_EVENT));
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$player])]);
        $this->web->read('game-tables.table', 'Partidas', [$ofHidden, $this->webGame('g', 'La de siempre', [$player], place: 'Local')]);
        $report = $this->generate($report);
        $read = fn (): array => array_map(function (Edition $edition) use ($report): string {
            $text = strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', '', (string) $this->printed($report, $edition, annex: true)->assertOk()->getContent()));

            return trim((string) preg_replace('/\s+/', ' ', str_replace([' - Borrador', 'Borrador'], '', $text)));
        }, Edition::cases());
        $before = $read();

        $closing = resolve(ReportClosingServiceInterface::class);
        $closing->close($report->id, $closing->prospect($report->id)->version);
        $this->assertSame(3, $report->activities()->count());
        $this->assertSame($before, $read());
        $this->assertStringContainsString('La de siempre', $before[0]);
        $this->assertStringNotContainsString('De las ocultas', implode(' ', $before));
    }

    private function generated(string $year = '2026'): ActivityReportModel
    {
        ActivityReportModel::query()->delete();

        return $this->generate($this->report($year));
    }

    private function write(ActivityReportModel $report, BoardTexts $texts): void
    {
        resolve(ReportTextsServiceInterface::class)->save($report->id, 0, $texts);
    }

    private function reviews(): ActivityReviewServiceInterface
    {
        return resolve(ActivityReviewServiceInterface::class);
    }

    private function version(ActivityReportModel $report, string $sourceId): string
    {
        return (string) $this->reviews()->report($report->id)->version($this->stored($report, $sourceId)->id);
    }

    private function correct(ActivityReportModel $report, string $sourceId, ActivityReviewDTO $data): void
    {
        $this->reviews()->correct($report->id, $this->stored($report, $sourceId)->id, $this->version($report, $sourceId), $data);
    }

    /**
     * @return TestResponse<Response>
     */
    private function printed(ActivityReportModel $report, Edition $edition = Edition::External, bool $annex = false): TestResponse
    {
        return $this->get(ActivityReportResource::getUrl('print', ['record' => $report, 'edicion' => $edition->value, ...$annex ? ['anexo' => 1] : []]));
    }

    /**
     * @return TestResponse<Response>
     */
    private function printedAt(string $id): TestResponse
    {
        return $this->get(ActivityReportResource::getUrl('index').'/'.$id.'/imprimir');
    }
}
