<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature\Filament;

use App\Application\PeriodActivities\DTOs\ActivityAttendanceDTO;
use App\Application\PeriodActivities\DTOs\ActivityCampaignDTO;
use App\Application\PeriodActivities\DTOs\ActivityPeopleDTO;
use App\Application\PeriodActivities\DTOs\ActivityPriceDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Application\Spreadsheets\Services\SpreadsheetWriterInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DOMDocument;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Modules\ActivityReport\Application\DTOs\ActivityByHandDTO;
use Modules\ActivityReport\Application\DTOs\ActivityReviewDTO;
use Modules\ActivityReport\Application\Services\ActivityReviewServiceInterface;
use Modules\ActivityReport\Application\Services\EditionContentsServiceInterface;
use Modules\ActivityReport\Application\Services\ReportClosingServiceInterface;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Review\AttendanceCorrection;
use Modules\ActivityReport\Domain\Review\Corrections;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Domain\ValueObjects\FiscalYear;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ViewActivityReport;
use Modules\ActivityReport\Filament\Support\EditionSpreadsheet;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\ActsWithReportPermissions;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use Modules\ActivityReport\Tests\Support\ReadsWorkbooks;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * An edition of a report as a spreadsheet, read from the file itself
 */
final class EditionSpreadsheetTest extends ModuleTestCase
{
    use ActsWithReportPermissions;
    use CreatesActivityReports;
    use GeneratesReports;
    use InteractsWithModulePanel;
    use ReadsWorkbooks;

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
        $this->members->approximate = false;
        $this->travelTo($this->at('2027-01-10 12:00'));
        $this->viewer = $this->userWith(ActivityReportPermissions::MANAGE);
        $this->viewer->forceFill(['name' => 'Marta Cuenta', 'display_name' => 'Marta Pública'])->save();
        $this->actingAs($this->viewer);
    }

    public function test_it_has_a_row_for_each_activity_in_the_order_they_were_held(): void
    {
        $member = $this->account();
        $this->members->member($member);
        $this->web->read('core.event', 'Eventos', [$this->activity(self::EVENT, PeriodActivityKind::Event, 'Jornadas', '2026-07-14 10:00', '2026-07-14 20:30', new ActivityPeopleDTO([$member], 2), new ActivityPeopleDTO([$this->account()]), place: 'Casa de la cultura', price: new ActivityPriceDTO(0, 1050), access: PeriodActivityAccess::Open)]);
        $this->web->read('game-tables.table', 'Partidas', [
            $this->activity('late', PeriodActivityKind::GameSession, 'Última', '2026-11-02 18:00'),
            $this->activity('early', PeriodActivityKind::GameSession, 'Primera', '2026-01-05 18:00'),
        ]);

        $rows = $this->rows($this->generated());

        $this->assertSame([
            'Fecha', 'Hora de inicio', 'Hora de fin', 'Tipo', 'Título', 'Evento al que pertenece', 'Campaña', 'Lugar', 'Acceso',
            'Precio para socios (euros)', 'Precio para no socios (euros)', 'Asistentes', 'Socios', 'No socios', 'Sin datos', 'Voluntarios', 'Cómo se contó',
        ], $rows[0]);
        $this->assertSame(['Primera', 'Jornadas', 'Última'], array_column(array_slice($rows, 1), 4));
        // Texts are texts and figures are figures, with the times where people see them
        $this->assertSame([
            '2026-07-14', '10:00', '20:30', 'Evento', 'Jornadas', null, null, 'Casa de la cultura', 'Abierta',
            0.0, 10.5, 3.0, 1.0, 2.0, 0.0, 1.0, 'Inscripciones confirmadas, no asistencia comprobada.',
        ], $rows[2]);
    }

    public function test_what_is_not_known_is_blank_and_never_a_zero(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->activity(self::EVENT, PeriodActivityKind::Event, 'Charla', '2026-03-14 10:00', attendance: ActivityAttendanceDTO::unknown())]);

        $this->assertSame(
            ['2026-03-14', '10:00', null, 'Evento', 'Charla', null, null, null, null, null, null, null, null, null, null, null, 'No se sabe cuánta gente asistió. No se sabe cuántos voluntarios hubo.'],
            $this->rows($this->generated())[1],
        );
    }

    /**
     * A game that nobody is said to run: its attendance is known, and the blank next to it has to be explained
     */
    public function test_a_blank_of_volunteers_says_why_and_a_zero_does_not(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$this->account()])]);
        $report = $this->generated();
        $this->assertSame([null, 'Asistencia registrada. No se sabe cuántos voluntarios hubo.'], array_slice($this->rows($report)[1], 15));

        $this->correct($report, 'g', new ActivityReviewDTO(new Corrections(volunteers: 0)));
        $this->assertSame([0.0, 'Asistencia registrada. Voluntarios indicados por la junta.'], array_slice($this->rows($report)[1], 15));
    }

    public function test_nobody_told_apart_is_no_zero_of_members(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->activity('g', PeriodActivityKind::GameSession, 'Mesa', '2026-03-14 10:00', people: new ActivityPeopleDTO([], 0, 4))]);

        $this->assertSame([4.0, null, null, 4.0], array_slice($this->rows($this->generated())[1], 11, 4));
    }

    /**
     * Only a time would read as if it had ended the same day
     */
    public function test_one_that_ends_another_day_says_which(): void
    {
        $this->web->read('core.event', 'Eventos', [
            $this->activity(self::EVENT, PeriodActivityKind::Event, 'Jornadas', '2026-03-14 10:00', '2026-03-16 20:00'),
            // The end is before the start for whoever looks at the clock: one hour later, with the time change
            $this->activity(self::OTHER_EVENT, PeriodActivityKind::Event, 'Noche', '2026-10-24 23:30', '2026-10-25 01:00'),
        ]);

        $this->assertSame(['2026-03-16 20:00', '2026-10-25 01:00'], array_column(array_slice($this->rows($this->generated()), 1), 2));
    }

    /**
     * Half past midnight is still the day before in UTC
     */
    public function test_the_day_is_the_one_people_see(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->activity('g', PeriodActivityKind::GameSession, 'De madrugada', '2026-07-15 00:30', '2026-07-15 01:30')]);

        $this->assertSame(['2026-07-15', '00:30', '01:30'], array_slice($this->rows($this->generated())[1], 0, 3));
    }

    /**
     * Neither tells when it was over. The first cannot be written any more, but may be stored.
     */
    public function test_an_end_that_is_not_after_the_start_is_blank(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [
            $this->activity('before', PeriodActivityKind::GameSession, 'Antes', '2026-03-14 10:00', '2026-03-14 12:00'),
            $this->activity('same', PeriodActivityKind::GameSession, 'A la vez', '2026-03-15 10:00', '2026-03-15 10:00'),
        ]);
        $report = $this->generated();
        $this->stored($report, 'before')->forceFill(['ends_at' => $this->at('2026-03-14 09:00')])->save();

        $this->assertSame([['10:00', null], ['10:00', null]], array_map(static fn (array $row): array => array_slice($row, 1, 2), array_slice($this->rows($report), 1)));
    }

    /**
     * Always the same, or two downloads of a closed report would differ
     */
    public function test_the_ones_that_start_together_are_in_the_order_they_are_stored_by(): void
    {
        $this->web->read('game-tables.table', 'Partidas', array_map(
            fn (string $id): PeriodActivityDTO => $this->activity($id, PeriodActivityKind::GameSession, $id, '2026-03-14 10:00'),
            ['a', 'b', 'c'],
        ));
        $report = $this->generated();
        // Not the order they were written in
        foreach (['a' => 'c', 'b' => 'a', 'c' => 'b'] as $title => $start) {
            ActivityReportActivityModel::query()->whereKey($this->stored($report, $title)->id)->update(['id' => $start.'0000000-0000-7000-8000-000000000000']);
        }

        $this->assertSame(['b', 'c', 'a'], array_column(array_slice($this->rows($report), 1), 4));
    }

    public function test_one_added_by_hand_says_who_gave_its_volunteers_only_when_there_are_any(): void
    {
        $report = $this->generated();
        foreach (['Con voluntarios' => 3, 'Sin saberlo' => null] as $title => $volunteers) {
            $this->reviews()->addByHand($report->id, new ActivityByHandDTO(
                PeriodActivityKind::Event,
                $this->at($volunteers === null ? '2026-03-15 10:00' : '2026-03-14 10:00'),
                null,
                new ActivityReviewDTO(new Corrections(title: $title, attendance: AttendanceCorrection::of(20), volunteers: $volunteers)),
            ));
        }

        $this->assertSame(
            [
                ['Con voluntarios', 3.0, 'Asistentes indicados por la junta. Voluntarios indicados por la junta.'],
                ['Sin saberlo', null, 'Asistentes indicados por la junta. No se sabe cuántos voluntarios hubo.'],
            ],
            array_map(static fn (array $row): array => [$row[4], $row[15], $row[16]], array_slice($this->rows($report), 1)),
        );
    }

    public function test_what_an_event_holds_is_left_out_unless_it_is_asked_for_and_then_says_it_is_not_added_up_apart(): void
    {
        $report = $this->reportWithEverything();

        $alone = array_slice($this->rows($report), 1);
        $this->assertNotContains('Mesa de las jornadas', array_column($alone, 4));

        $all = array_slice($this->rows($report, withThoseWithin: true), 1);
        $this->assertCount(count($alone) + 1, $all);
        foreach (['0', '', 'true', '11'] as $other) {
            $this->assertCount(count($alone) + 1, $this->rowsOf($this->bytes($this->get($this->address($report->id).'?incluidas='.$other))));
        }
        $within = array_find($all, static fn (array $row): bool => $row[4] === 'Mesa de las jornadas');
        $this->assertSame(['Partida', 'Jornadas', 1.0, 'Asistencia registrada. No se sabe cuántos voluntarios hubo. Forma parte de un evento y no se suma aparte.'], [$within[3] ?? null, $within[5] ?? null, $within[11] ?? null, $within[16] ?? null]);
    }

    /**
     * What makes the sheet useful: adding up a column gives what the report says. The volunteers of the summary
     * are different people, so they are no sum.
     */
    public function test_each_column_adds_up_to_the_summary_of_its_edition(): void
    {
        $report = $this->reportWithEverything();

        foreach (Edition::cases() as $edition) {
            $rows = array_slice($this->rows($report, $edition), 1);
            $totals = resolve(EditionContentsServiceInterface::class)->of($report->id, $edition)->totals;
            $sum = static fn (int $column): int => (int) array_sum(array_column($rows, $column));

            $this->assertSame([$totals->activities, $totals->attendances, $totals->members, $totals->nonMembers, $totals->noData], [count($rows), $sum(11), $sum(12), $sum(13), $sum(14)], $edition->value);
            $this->assertSame($totals->withoutAttendance, count(array_filter($rows, static fn (array $row): bool => $row[11] === null)), $edition->value);
        }
    }

    public function test_a_tournament_and_its_event_are_one_row(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->activity(self::EVENT, PeriodActivityKind::Event, 'Fiesta', '2026-03-14 10:00')]);
        $this->web->read('tournaments.tournament', 'Torneos', [$this->activity('cup', PeriodActivityKind::Tournament, 'Copa', '2026-03-14 10:00', eventId: self::EVENT)]);

        $rows = $this->rows($this->generated(), withThoseWithin: true);

        $this->assertCount(2, $rows);
        $this->assertSame(['Torneo', 'Copa', 'Fiesta'], array_slice($rows[1], 3, 3));
    }

    /**
     * «Sesión 1» alone does not tell which
     */
    public function test_a_session_says_its_campaign_and_the_rest_leave_it_blank(): void
    {
        $this->web->read('game-tables.campaign_session', 'Sesiones de campaña', [
            $this->activity('s1', PeriodActivityKind::CampaignSession, 'Sesión 1', '2026-03-14 10:00', campaign: new ActivityCampaignDTO('east', 'La Marca del Este')),
            $this->activity('s2', PeriodActivityKind::CampaignSession, 'Sesión perdida', '2026-03-15 10:00'),
            $this->activity('s3', PeriodActivityKind::CampaignSession, 'Sesión 1', '2026-03-16 10:00', campaign: new ActivityCampaignDTO('sum', '=1+1')),
        ]);
        $this->web->read('game-tables.table', 'Partidas', [$this->activity('g', PeriodActivityKind::GameSession, 'Mesa suelta', '2026-03-17 10:00')]);
        $bytes = $this->bytes($this->download($this->generated()));

        $this->assertSame(
            [['Sesión 1', null, 'La Marca del Este'], ['Sesión perdida', null, null], ['Sesión 1', null, '=1+1'], ['Mesa suelta', null, null]],
            array_map(static fn (array $row): array => array_slice($row, 4, 3), array_slice($this->rowsOf($bytes), 1)),
        );
        $this->assertStringNotContainsString('<f', $this->partOf($bytes, 'xl/worksheets/sheet1.xml'));
    }

    public function test_a_campaign_only_for_the_members_is_nowhere_in_the_external_file(): void
    {
        $this->web->read('game-tables.campaign_session', 'Sesiones de campaña', [
            $this->activity('inside', PeriodActivityKind::CampaignSession, 'Sesión 1', '2026-03-14 10:00', campaign: new ActivityCampaignDTO('inner', 'Campaña interna')),
            $this->activity('open', PeriodActivityKind::CampaignSession, 'Sesión 1', '2026-03-15 10:00', campaign: new ActivityCampaignDTO('outer', 'Campaña abierta')),
        ]);
        $report = $this->generated();
        $this->correct($report, 'inside', new ActivityReviewDTO(new Corrections, false, true));

        foreach ([false, true] as $withThoseWithin) {
            $external = $this->bytes($this->download($report, Edition::External, $withThoseWithin));
            $this->assertSame(['Campaña', 'Campaña abierta'], array_column($this->rowsOf($external), 6));
            $this->assertStringNotContainsString('Campaña interna', $this->everythingIn($external));
            $this->assertSame(['Campaña', 'Campaña interna', 'Campaña abierta'], array_column($this->rows($report, Edition::Members, $withThoseWithin), 6));
        }
    }

    public function test_it_says_what_the_board_corrected_and_how_the_rest_was_counted(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->activity(self::EVENT, PeriodActivityKind::Event, 'De la web', '2026-03-14 10:00')]);
        $this->web->read('game-tables.table', 'Partidas', [
            $this->activity('asked', PeriodActivityKind::GameSession, 'Con inscritos', '2026-03-15 10:00', attendance: ActivityAttendanceDTO::confirmedRegistrations(new ActivityPeopleDTO([$this->account()]))),
            $this->activity('guest', PeriodActivityKind::GameSession, 'Con invitado', '2026-03-16 10:00', volunteers: new ActivityPeopleDTO([], 1)),
        ]);
        $report = $this->generated();
        $this->correct($report, self::EVENT, new ActivityReviewDTO(new Corrections(title: 'De la junta', place: 'Plaza', attendance: AttendanceCorrection::of(20, 12, 5, 3), volunteers: 4, memberCents: 250)));

        $rows = $this->rows($report);

        $this->assertSame(['De la junta', null, null, 'Plaza', null, 2.5, null, 20.0, 12.0, 5.0, 3.0, 4.0, 'Asistentes indicados por la junta. Voluntarios indicados por la junta.'], array_slice($rows[1], 4));
        $this->assertSame('Inscripciones confirmadas, no asistencia comprobada. No se sabe cuántos voluntarios hubo.', $rows[2][16]);
    }

    public function test_volunteers_that_are_a_minimum_are_a_figure_and_say_so(): void
    {
        $this->web->read('core.event', 'Eventos', [$this->activity(self::EVENT, PeriodActivityKind::Event, 'Fiesta', '2026-03-14 10:00')]);
        $this->web->read('tournaments.tournament', 'Torneos', [$this->activity('cup', PeriodActivityKind::Tournament, 'Copa', '2026-03-14 10:00', eventId: self::EVENT)]);
        $report = $this->generated();
        $this->correct($report, self::EVENT, new ActivityReviewDTO(new Corrections(volunteers: 9)));

        $this->assertSame([9.0, 'Asistencia registrada. Los voluntarios son un mínimo.'], array_slice($this->rows($report)[1], 15));
    }

    public function test_approximate_figures_of_members_say_so_only_where_there_are_any(): void
    {
        $member = $this->account();
        $this->members->member($member);
        $this->members->approximate = true;
        $this->web->read('game-tables.table', 'Partidas', [
            $this->activity('known', PeriodActivityKind::GameSession, 'Con socio', '2026-03-14 10:00', people: new ActivityPeopleDTO([$member])),
            $this->activity('unknown', PeriodActivityKind::GameSession, 'Sin datos', '2026-03-15 10:00', people: new ActivityPeopleDTO([], 0, 2)),
        ]);

        $this->assertSame(
            ['Asistencia registrada. El reparto entre socios y no socios es aproximado. No se sabe cuántos voluntarios hubo.', 'Asistencia registrada. No se sabe cuántos voluntarios hubo.'],
            array_column(array_slice($this->rows($this->generated()), 1), 16),
        );
    }

    /**
     * Whoever opens it may trust it: nothing that somebody wrote runs
     */
    public function test_a_text_is_never_a_formula(): void
    {
        $titles = ['=1+1', '+34 600 000 000', '-2', '@SUM(A1:A9)', '=HYPERLINK("https://example.org";"Pulsa")', '  =1+1', '007'];
        $this->web->read('game-tables.table', 'Partidas', array_map(
            fn (string $title, int $index): PeriodActivityDTO => $this->activity('g'.$index, PeriodActivityKind::GameSession, $title, sprintf('2026-03-%02d 10:00', $index + 1), place: $title),
            $titles,
            array_keys($titles),
        ));
        $bytes = $this->bytes($this->download($this->generated()));

        $rows = array_slice($this->rowsOf($bytes), 1);
        $this->assertSame(array_map(mb_trim(...), $titles), array_map(static fn (array $row): string => mb_trim((string) $row[4]), $rows));
        $this->assertSame(array_column($rows, 4), array_column($rows, 7));
        $this->assertStringNotContainsString('<f', $this->partOf($bytes, 'xl/worksheets/sheet1.xml'));
    }

    public function test_nothing_hidden_nor_of_the_other_edition_is_anywhere_in_the_file(): void
    {
        $this->web->read('core.event', 'Eventos', [
            $this->activity(self::EVENT, PeriodActivityKind::Event, 'Nombre de la web', '2026-03-14 10:00', people: new ActivityPeopleDTO([], 7919)),
            $this->activity(self::OTHER_EVENT, PeriodActivityKind::Event, 'Asamblea interna', '2026-03-15 10:00'),
        ]);
        $this->web->read('game-tables.table', 'Partidas', [
            $this->activity('hidden', PeriodActivityKind::GameSession, 'Partida oculta', '2026-03-16 10:00'),
            $this->activity('inside', PeriodActivityKind::GameSession, 'Dentro de la asamblea', '2026-03-15 11:00', eventId: self::OTHER_EVENT),
        ]);
        $report = $this->generated();
        $this->correct($report, self::EVENT, new ActivityReviewDTO(new Corrections(title: 'Nombre de la junta', attendance: AttendanceCorrection::of(20)), true, true));
        $this->correct($report, self::OTHER_EVENT, new ActivityReviewDTO(new Corrections, false, true));
        $this->reviews()->hide($report->id, $this->stored($report, 'hidden')->id, $this->version($report, 'hidden'));

        foreach ([false, true] as $withThoseWithin) {
            $external = $this->everythingIn($this->bytes($this->download($report, Edition::External, $withThoseWithin)));
            $members = $this->everythingIn($this->bytes($this->download($report, Edition::Members, $withThoseWithin)));

            $this->assertStringContainsString('Nombre de la junta', $external);
            $this->assertStringContainsString('Asamblea interna', $members);
            foreach (['Nombre de la web', '7919', 'Partida oculta', 'Marta'] as $never) {
                $this->assertStringNotContainsString($never, $external);
                $this->assertStringNotContainsString($never, $members);
            }
            foreach (['Asamblea interna', 'Dentro de la asamblea', 'ara socios (', 'dición'] as $onlyForMembers) {
                $this->assertStringNotContainsString($onlyForMembers, str_replace('Precio para socios (euros)', '', $external));
            }
        }
    }

    public function test_the_file_says_what_it_is_and_the_external_one_not_that_there_is_another(): void
    {
        $report = $this->generated();

        $this->assertFile('Memoria de actividades 2026 - Borrador.xlsx', 'Actividades (borrador)', $this->download($report));
        $this->assertFile('Memoria de actividades 2026 - Para socios - Borrador.xlsx', 'Para socios (borrador)', $this->download($report, Edition::Members));

        $report->forceFill(['status' => ReportStatus::Closed])->save();
        $this->assertFile('Memoria de actividades 2026.xlsx', 'Actividades', $this->download($report));
        $this->assertFile('Memoria de actividades 2026 - Para socios.xlsx', 'Para socios', $this->download($report, Edition::Members));
    }

    /**
     * The year is written by hand
     */
    public function test_any_year_makes_a_name_a_file_can_have(): void
    {
        $report = $this->generated();

        foreach (['2025/2026' => '2025-2026', '..\\2026' => '..-2026', '50 % ½⁄"a"' => '50 % ½⁄-a-'] as $year => $inTheName) {
            $report->forceFill(['fiscal_year' => $year])->save();
            $this->assertFile("Memoria de actividades {$inTheName} - Borrador.xlsx", 'Actividades (borrador)', $this->download($report));
        }
    }

    /**
     * In the properties of the file: the name it has, as it was written, and nobody's
     */
    public function test_its_title_is_the_name_of_the_file_and_it_has_no_author(): void
    {
        $report = $this->generated();
        $rows = $this->rows($report);
        $this->assertProperties('Memoria de actividades 2026 - Borrador', $this->download($report));
        $this->assertProperties('Memoria de actividades 2026 - Para socios - Borrador', $this->download($report, Edition::Members));

        $report->forceFill(['status' => ReportStatus::Closed, 'fiscal_year' => 'Año 2025/2026 "Dragón" & <más>'])->save();
        $this->assertProperties('Memoria de actividades Año 2025/2026 "Dragón" & <más>', $this->download($report));
        $this->assertProperties('Memoria de actividades Año 2025/2026 "Dragón" & <más> - Para socios', $this->download($report, Edition::Members));
        $this->assertSame($rows, $this->rows($report));
    }

    /**
     * A title that is too long or not a single line leaves no file at all
     */
    public function test_no_year_that_can_be_stored_stops_the_file(): void
    {
        $report = $this->generated();

        foreach ([str_repeat('ñ', FiscalYear::MAX_LENGTH) => str_repeat('ñ', FiscalYear::MAX_LENGTH), "2026\u{2028}2027" => '2026 2027', "2026\u{2029}2027" => '2026 2027'] as $year => $inTheTitle) {
            $report->forceFill(['fiscal_year' => $year])->save();
            $this->assertProperties("Memoria de actividades {$inTheTitle} - Para socios - Borrador", $this->download($report, Edition::Members));
        }
    }

    /**
     * The headings must differ from each other and the name of a sheet is short, or there is no file at all
     */
    public function test_there_is_a_file_in_every_language(): void
    {
        $report = $this->generated();

        foreach (['es' => ['Fecha', 'Cómo se contó'], 'en' => ['Date', 'How it was counted']] as $locale => $headings) {
            app()->setLocale($locale);

            foreach (Edition::cases() as $edition) {
                $heading = $this->rowsOf((string) resolve(SpreadsheetWriterInterface::class)->write(EditionSpreadsheet::of(resolve(EditionContentsServiceInterface::class)->of($report->id, $edition), true)))[0];
                $this->assertSame($headings, [$heading[0], $heading[16]]);
            }
        }
    }

    public function test_without_activities_it_has_only_its_header(): void
    {
        $this->assertCount(1, $this->rows($this->generated()));
    }

    public function test_only_who_manages_the_reports_downloads_it_and_nobody_else_learns_if_it_exists(): void
    {
        $report = $this->generated();
        $unknown = Str::uuid7()->toString();

        $this->requestTo($unknown)->assertNotFound();
        $this->requestTo('no-es-un-id')->assertNotFound();

        $this->actingAs($this->userWith());
        foreach ([$report->id, $unknown, 'no-es-un-id'] as $id) {
            $this->requestTo($id)->assertForbidden();
        }

        // Without the panel's own middleware, which sends to sign in first
        auth()->logout();
        $this->download($report)->assertForbidden();
    }

    public function test_nobody_keeps_a_copy_on_the_way(): void
    {
        $response = $this->download($this->generated())->assertOk();

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));
    }

    public function test_one_that_was_never_generated_or_has_another_period_since_is_not_downloaded(): void
    {
        $never = $this->report('2026');
        $this->download($never)->assertNotFound();
        Livewire::test(ViewActivityReport::class, ['record' => $never->id])->assertActionHidden('spreadsheet');

        $report = $this->generated();
        $report->forceFill(['fiscal_year' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31'])->save();
        $this->download($report)->assertNotFound();
        Livewire::test(ViewActivityReport::class, ['record' => $report->id])
            ->assertActionVisible('spreadsheet')
            ->assertActionDisabled('spreadsheet')
            ->assertSeeHtml('El periodo ha cambiado desde la última vez que se generó. Regenera la memoria para descargarla.');
    }

    public function test_an_edition_that_does_not_exist_is_the_external_one(): void
    {
        $address = $this->address($this->generated()->id);

        foreach (['?edicion=nada', '?edicion[]=members', '?edicion=', '?incluidas[]=1'] as $query) {
            $this->assertFile('Memoria de actividades 2026 - Borrador.xlsx', 'Actividades (borrador)', $this->get($address.$query));
        }
    }

    /**
     * A form of the browser, so what is downloaded is what is chosen when it is pressed
     */
    public function test_the_dialog_asks_for_the_edition_and_warns_of_what_would_count_twice(): void
    {
        $report = $this->generated();

        foreach ([ReportStatus::Draft, ReportStatus::Closed] as $status) {
            $report->forceFill(['status' => $status])->save();
            $dialog = Livewire::test(ViewActivityReport::class, ['record' => $report->id])->mountAction('spreadsheet')->assertActionMounted('spreadsheet');
            $page = $dialog->instance();
            $this->assertInstanceOf(ViewActivityReport::class, $page);
            $action = $page->getMountedAction();
            // Browsers drop a form within another
            $this->assertFalse($action?->hasFormWrapper());
            $content = $action->getModalContent();
            $this->assertInstanceOf(View::class, $content);
            $html = $content->render();

            $this->assertMatchesRegularExpression('/<form[^>]*method="get"[^>]*action="'.preg_quote($this->address($report->id), '/').'"/s', $html);
            $this->assertMatchesRegularExpression('/<input[^>]*name="edicion"[^>]*value="external"[^>]*checked/s', $html);
            $this->assertMatchesRegularExpression('/<input[^>]*name="edicion"[^>]*value="members"(?![^>]*checked)/s', $html);
            $this->assertMatchesRegularExpression('/<input[^>]*name="incluidas"[^>]*value="1"(?![^>]*checked)/s', $html);
            $this->assertStringContainsString('La última columna dice cuáles son', $html);
        }
    }

    public function test_while_only_looking_it_is_downloaded_too(): void
    {
        $report = $this->generated();
        resolve(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $this->viewer, ImpersonationMode::ReadOnly, 'log-id');

        Livewire::test(ViewActivityReport::class, ['record' => $report->id])->mountAction('spreadsheet')->assertActionMounted('spreadsheet');
        $this->assertStringNotContainsString('Marta', $this->everythingIn($this->bytes($this->download($report)->assertOk())));
    }

    /**
     * What closing deletes was not on the sheet, and what a deleted event kept out of it does not come in
     */
    public function test_closing_changes_nothing_of_the_rows(): void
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
        $read = fn (): array => array_map(fn (Edition $edition): array => $this->rows($report, $edition, withThoseWithin: true), Edition::cases());
        $before = $read();

        $closing = resolve(ReportClosingServiceInterface::class);
        $closing->close($report->id, $closing->prospect($report->id)->version);
        $this->assertSame(3, $report->activities()->count());
        $this->assertSame($before, $read());
        // The headings, the event and the game
        $this->assertCount(3, $before[0]);
    }

    private function reportWithEverything(): ActivityReportModel
    {
        [$member, $other] = [$this->account(), $this->account()];
        $this->members->member($member);
        $this->web->read('core.event', 'Eventos', [
            $this->activity(self::EVENT, PeriodActivityKind::Event, 'Jornadas', '2026-03-14 10:00', people: new ActivityPeopleDTO([$member, $other], 3, 1), volunteers: new ActivityPeopleDTO([$member])),
            $this->activity(self::OTHER_EVENT, PeriodActivityKind::Event, 'Asamblea', '2026-05-02 10:00', people: new ActivityPeopleDTO([$member])),
        ]);
        $this->web->read('game-tables.table', 'Partidas', [
            $this->activity('within', PeriodActivityKind::GameSession, 'Mesa de las jornadas', '2026-03-14 11:00', people: new ActivityPeopleDTO([$member]), eventId: self::EVENT),
            $this->activity('loose', PeriodActivityKind::GameSession, 'Mesa suelta', '2026-04-01 11:00', people: new ActivityPeopleDTO([$member, $other], 0, 2)),
            $this->activity('nobody-knows', PeriodActivityKind::GameSession, 'Sin apuntar', '2026-04-02 11:00', attendance: ActivityAttendanceDTO::unknown()),
            $this->activity('anonymous', PeriodActivityKind::GameSession, 'Sin reparto', '2026-04-03 11:00', people: new ActivityPeopleDTO([], 0, 4)),
        ]);
        $report = $this->generated();
        $this->correct($report, self::OTHER_EVENT, new ActivityReviewDTO(new Corrections, false, true));
        $this->correct($report, 'loose', new ActivityReviewDTO(new Corrections(attendance: AttendanceCorrection::of(9, 4, 3, 2)), true, true));

        return $report;
    }

    private function activity(
        string $id,
        PeriodActivityKind $kind,
        string $title,
        string $at,
        ?string $until = null,
        ?ActivityPeopleDTO $people = null,
        ?ActivityPeopleDTO $volunteers = null,
        ?ActivityAttendanceDTO $attendance = null,
        ?string $eventId = null,
        ?string $place = null,
        ?ActivityPriceDTO $price = null,
        ?PeriodActivityAccess $access = null,
        ?ActivityCampaignDTO $campaign = null,
    ): PeriodActivityDTO {
        $people ??= new ActivityPeopleDTO([$this->account()]);

        if ($kind === PeriodActivityKind::Event) {
            $attendance instanceof ActivityAttendanceDTO
                ? null
                : $this->webEvent($id, accounts: $people->userIds, guests: $people->guests, unidentified: $people->unidentified);
            $attendance = ActivityAttendanceDTO::unknown();
        }

        return new PeriodActivityDTO(
            id: $id,
            kind: $kind,
            title: $title,
            startsAt: $this->at($at),
            endsAt: $until === null ? null : $this->at($until),
            attendance: $attendance ?? ActivityAttendanceDTO::actual($people),
            volunteers: $volunteers,
            place: $place,
            eventId: $eventId,
            campaign: $campaign,
            price: $price,
            access: $access,
        );
    }

    private function generated(): ActivityReportModel
    {
        ActivityReportModel::query()->delete();

        return $this->generate($this->report('2026'));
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
     * @return list<list<string|float|null>>
     */
    private function rows(ActivityReportModel $report, Edition $edition = Edition::External, bool $withThoseWithin = false): array
    {
        return $this->rowsOf($this->bytes($this->download($report, $edition, $withThoseWithin)));
    }

    /**
     * @return TestResponse<Response>
     */
    private function download(ActivityReportModel $report, Edition $edition = Edition::External, bool $withThoseWithin = false): TestResponse
    {
        return $this->get($this->address($report->id).'?'.http_build_query(['edicion' => $edition->value, ...$withThoseWithin ? ['incluidas' => 1] : []]));
    }

    /**
     * @return TestResponse<Response>
     */
    private function requestTo(string $id): TestResponse
    {
        return $this->get($this->address($id));
    }

    private function address(string $id): string
    {
        return ActivityReportResource::getUrl('index').'/'.$id.'/hoja-de-calculo';
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function bytes(TestResponse $response): string
    {
        return (string) $response->assertOk()->getContent();
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertFile(string $name, string $sheet, TestResponse $response): void
    {
        $this->assertStringContainsString("filename*=utf-8''".rawurlencode($name), $this->named((string) $response->assertOk()->headers->get('Content-Disposition'), $name));
        $this->assertStringContainsString('<sheet name="'.$sheet.'"', $this->partOf($this->bytes($response), 'xl/workbook.xml'));
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertProperties(string $title, TestResponse $response): void
    {
        $properties = new DOMDocument;
        $this->assertTrue($properties->loadXML($this->partOf($this->bytes($response), 'docProps/core.xml')));

        $this->assertSame([$title, ''], array_map(
            static fn (string $name): ?string => $properties->getElementsByTagNameNS('http://purl.org/dc/elements/1.1/', $name)->item(0)?->textContent,
            ['title', 'creator'],
        ));
    }

    /**
     * A name in plain ASCII needs no second form
     */
    private function named(string $disposition, string $name): string
    {
        return $disposition === 'attachment; filename="'.$name.'"' ? "filename*=utf-8''".rawurlencode($name) : $disposition;
    }
}
