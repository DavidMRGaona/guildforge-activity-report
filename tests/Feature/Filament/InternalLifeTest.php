<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature\Filament;

use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ViewActivityReport;
use Modules\ActivityReport\Filament\Support\ClosingActions;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\ActsWithReportPermissions;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use Modules\ActivityReport\Tests\Support\ReadsWorkbooks;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The internal life of the association wherever it is read: the paper of the members, the page of the
 * report and the dialog that closes it. And nowhere in the external edition.
 */
final class InternalLifeTest extends ModuleTestCase
{
    use ActsWithReportPermissions;
    use CreatesActivityReports;
    use GeneratesReports;
    use InteractsWithModulePanel;
    use ReadsWorkbooks;

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([ActivityReportResource::class]);
        $this->fakeWeb();
        $this->travelTo($this->at('2027-01-10 12:00'));
        $this->actingAs($this->userWith(ActivityReportPermissions::MANAGE));
    }

    public function test_the_members_read_the_names_and_figures_they_are_given(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$this->account()])]);
        $this->periodTotals->read('forum.activity', 'Foro', [new PeriodTotalDTO('posts', 'Mensajes', 14234), new PeriodTotalDTO('discussions', 'Conversaciones nuevas', 0)])
            ->read('surveys.survey', 'Encuestas', [new PeriodTotalDTO('answers', 'Respuestas', 57)]);

        $html = $this->printed($this->generate($this->report('2026')), Edition::Members);

        $this->assertSame(1, substr_count($html, '<h2>Vida interna</h2>'));
        // After the activities. A 0 that was read is one
        $this->assertMatchesRegularExpression('#Partidas sueltas.*<h2>Vida interna</h2>.*<h3>Foro</h3>.*Mensajes</dt>\s*<dd class="value">14\.234</dd>.*Conversaciones nuevas</dt>\s*<dd class="value">0</dd>.*<h3>Encuestas</h3>.*Respuestas</dt>\s*<dd class="value">57</dd>#s', $html);
        foreach (['No se pudo leer', 'Puede faltar', 'Cuenta hasta', 'puede faltar'] as $notice) {
            $this->assertStringNotContainsString($notice, $html);
        }
    }

    public function test_without_any_source_there_is_no_section(): void
    {
        $this->assertStringNotContainsString('Vida interna', $this->printed($this->generate($this->report('2026')), Edition::Members));
        $this->page(ActivityReportModel::query()->sole())->assertDontSee('ida interna');
    }

    /**
     * Neither the figures, nor the names, nor that something could not be read: it would tell of what this
     * edition does not have
     */
    public function test_nothing_of_it_is_sent_in_the_external_edition(): void
    {
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g', players: [$this->account()])]);
        $this->periodTotals->read('forum.activity', 'Foro interno', [new PeriodTotalDTO('posts', 'Mensajes escritos', 7919)]);
        $report = $this->generate($this->report('2026'));
        $plain = $this->printed($report);

        $this->periodTotals->read('surveys.survey', 'Encuestas del año', [new PeriodTotalDTO('answers', 'Respuestas dadas', 6833)])
            ->failed('forum.activity', 'Foro interno')->failed('bookings.use', 'Uso del local')->unavailable('activity-report')->modulesUnreadable();
        $report = $this->generate($report);
        $members = $this->printed($report, Edition::Members);
        foreach (['7.919', '6.833', 'Uso del local', 'No se pudo leer'] as $internal) {
            $this->assertStringContainsString($internal, $members);
        }

        foreach ([false, true] as $annex) {
            $external = $this->printed($report, annex: $annex);
            $this->assertStringContainsString('wire:snapshot', $external);

            foreach (['ida interna', 'Foro', 'Encuestas', 'Uso del local', 'Mensajes', 'Respuestas', '7.919', '6.833', 'forum.activity', 'internal', 'uede faltar', 'no se pudo leer', 'No se pudo leer', 'posts'] as $internal) {
                $this->assertStringNotContainsString($internal, $external, $internal);
            }
        }
        // The very same sheet, whatever happens inside
        $this->assertSame($this->sheet($plain), $this->sheet($this->printed($report)));

        foreach (Edition::cases() as $edition) {
            $file = $this->everythingIn((string) $this->get(ActivityReportResource::getUrl('index')."/{$report->id}/hoja-de-calculo?edicion={$edition->value}")->assertOk()->getContent());
            foreach (['Foro', 'Encuestas', 'ida interna', '7919', '6833', 'Uso del local'] as $internal) {
                $this->assertStringNotContainsString($internal, $file, $internal);
            }
        }
    }

    public function test_a_name_is_never_markup(): void
    {
        $this->periodTotals->read('forum.activity', '<b>Foro</b>', [new PeriodTotalDTO('posts', '<img src=x>', 4)]);
        $report = $this->generate($this->report('2026'));

        foreach ([$this->printed($report, Edition::Members), $this->page($report)->html()] as $html) {
            $this->assertStringContainsString('&lt;b&gt;Foro&lt;/b&gt;', $html);
            $this->assertStringContainsString('&lt;img src=x&gt;', $html);
            $this->assertStringNotContainsString('<b>Foro', $html);
            $this->assertStringNotContainsString('<img src=x', $html);
        }
    }

    public function test_what_could_not_be_read_says_so_and_has_no_zero(): void
    {
        $this->periodTotals->failed('forum.activity', 'Foro');
        $report = $this->generate($this->report('2026'));

        $html = $this->printed($report, Edition::Members);
        $this->assertMatchesRegularExpression('#<h3>Foro</h3>\s*(<!--.*?-->\s*)*<p>No se pudo leer al preparar la memoria\.</p>#s', $html);
        $this->assertStringNotContainsString('puede faltar', $html);
        $text = $this->text($this->page($report));
        $this->assertStringContainsString('No se han podido leer las cifras de vida interna de: Foro No hay nada suyo en la memoria.', $text);
        // Only in the notice, not as a group without figures
        $this->assertStringNotContainsString('Cuánto hubo en el periodo', $text);
        $this->assertSame(1, substr_count($text, 'Foro'));

        $this->periodTotals->read('surveys.survey', 'Encuestas', [new PeriodTotalDTO('answers', 'Respuestas', 3)]);
        $text = $this->text($this->page($this->generate($report)));
        $this->assertStringContainsString('Cuánto hubo en el periodo', $text);
        $this->assertSame([1, 1], [substr_count($text, 'Foro'), substr_count($text, 'Encuestas')]);
    }

    /**
     * Those of June would pass for the ones of the whole year
     */
    public function test_figures_read_before_the_end_of_the_period_say_until_when_they_go(): void
    {
        $this->travelTo($this->at('2026-06-15 10:00'));
        $this->periodTotals->read('forum.activity', 'Foro', [new PeriodTotalDTO('posts', 'Mensajes', 412)]);
        $report = $this->generate($this->report('2026'));
        $this->assertMatchesRegularExpression('#Mensajes</dt>\s*<dd class="value">412</dd>.*Cuenta hasta el 15/06/2026 10:00\.#s', $this->printed($report, Edition::Members));
        $this->assertStringNotContainsString('Cuenta hasta', $this->printed($report));

        // Each its own while the period goes on
        $this->travelTo($this->at('2026-09-01 10:00'));
        $this->periodTotals->failed('forum.activity', 'Foro')->read('surveys.survey', 'Encuestas', [new PeriodTotalDTO('answers', 'Respuestas', 9)]);
        $report = $this->generate($report);
        $this->assertMatchesRegularExpression('#<h3>Foro</h3>.*Cuenta hasta el 15/06/2026 10:00\..*<h3>Encuestas</h3>.*Cuenta hasta el 01/09/2026 10:00\.#s', $this->printed($report, Edition::Members));

        $this->travelTo($this->at('2027-01-10 12:00'));
        $this->periodTotals->failed('forum.activity', 'Foro');
        $report = $this->generate($report);
        $this->assertMatchesRegularExpression('#Mensajes</dt>\s*<dd class="value">412</dd>.*Cuenta hasta el 15/06/2026 10:00\.#s', $this->printed($report, Edition::Members));
        $this->page($report)
            ->assertSee('No se han podido leer las cifras de vida interna de: Foro')
            ->assertSee('Lo que ya había en la memoria se queda como estaba el 15/06/2026 10:00.');

        // Once the period was over nothing is missing from them
        $this->periodTotals->read('forum.activity', 'Foro', [new PeriodTotalDTO('posts', 'Mensajes', 800)]);
        $report = $this->generate($report);
        $this->travel(1)->days();
        $this->periodTotals->failed('forum.activity', 'Foro');
        $html = $this->printed($this->generate($report), Edition::Members);
        $this->assertStringContainsString('800', $html);
        $this->assertStringNotContainsString('Cuenta hasta', $html);
    }

    public function test_when_a_module_could_not_be_asked_the_members_are_told_that_something_may_be_missing(): void
    {
        foreach (['unavailable' => ['forum'], 'modulesUnreadable' => []] as $how => $with) {
            $this->fakeWeb();
            $this->periodTotals->{$how}(...$with);
            $report = $this->generate($this->report('2026'));

            $html = $this->printed($report, Edition::Members);
            $this->assertStringContainsString('<h2>Vida interna</h2>', $html);
            $this->assertStringContainsString('Puede faltar alguna cifra', $html);
            // No activity is
            $this->assertStringNotContainsString('puede faltar alguna actividad', $html);
            $this->assertStringNotContainsString('uede faltar', $this->printed($report));
            $report->delete();
        }
    }

    public function test_the_page_of_the_report_says_the_figures_and_where_they_are_shown(): void
    {
        $this->periodTotals->read('forum.activity', 'Foro', [new PeriodTotalDTO('posts', 'Mensajes', 14234), new PeriodTotalDTO('discussions', 'Conversaciones nuevas', 0)]);

        $this->page($this->generate($this->report('2026')))
            ->assertSeeInOrder(['Socios de la asociación', 'Vida interna', 'Solo sale en la edición para socios.', 'Foro', 'Mensajes', '14.234', 'Conversaciones nuevas', '0'])
            ->assertDontSee('No se han podido leer');
    }

    /**
     * A module that is off for one contract is off for the other
     */
    public function test_the_same_module_is_never_told_twice(): void
    {
        foreach ([$this->web, $this->periodTotals] as $contract) {
            $contract->unavailable('un-modulo-caido')->inactive('un-modulo-apagado')->uninstalled('Reservas');
        }
        $this->periodTotals->unavailable('otro-modulo-caido');
        $report = $this->generate($this->report('2026'));

        $text = $this->text($this->page($report));
        foreach (['no respondían estos módulos: un-modulo-caido, otro-modulo-caido' => 1, 'Módulos que no estaban en marcha al generarla: un-modulo-apagado' => 1, 'Módulos desinstalados: Reservas' => 1, 'un-modulo-caido' => 1, 'Reservas' => 1] as $said => $times) {
            $this->assertSame($times, substr_count($text, $said), $said);
        }

        foreach ([[true, false], [false, true], [true, true]] as [$activities, $totals]) {
            $this->fakeWeb();

            if ($activities) {
                $this->web->modulesUnreadable();
            }

            if ($totals) {
                $this->periodTotals->modulesUnreadable();
            }

            $this->assertSame(1, substr_count($this->text($this->page($this->generate($report))), 'No se pudo comprobar qué módulos estaban en marcha'));
        }
    }

    /**
     * The activities of a module that is gone stay, its totals do not
     */
    public function test_a_module_that_does_not_run_is_said_to_lose_its_figures(): void
    {
        $this->periodTotals->read('forum.activity', 'Foro', [new PeriodTotalDTO('posts', 'Mensajes', 412)]);
        $report = $this->generate($this->report('2026'));
        $this->fakeWeb();
        $this->web->inactive('forum');
        $this->periodTotals->inactive('forum');

        $page = $this->page($this->generate($report))
            ->assertSee('Las actividades suyas que ya hubiera en la memoria se quedan como estaban.')
            // It may be one that never had any
            ->assertSee('Si alguno tenía cifras de vida interna, ya no salen.');
        // In what is read: the page has ids made at random
        $this->assertStringNotContainsString('412', $this->text($page));
        $this->assertStringNotContainsString('ida interna', $this->printed($report, Edition::Members));

        $this->fakeWeb();
        $this->web->uninstalled('Foro');
        $this->page($this->generate($report))->assertSee('Si alguno tenía cifras de vida interna, ya no salen.');
    }

    public function test_what_could_not_be_read_is_said_before_closing_and_does_not_stop_it(): void
    {
        $this->web->failed('tournaments.tournament', 'Torneos');
        $this->periodTotals->failed('forum.activity', 'Foro')->failed('tournaments.use', 'Torneos')->read('surveys.survey', 'Encuestas', [new PeriodTotalDTO('answers', 'Respuestas', 1)]);
        $report = $this->generate($this->report('2026'));
        $this->page($report)->mountAction(ClosingActions::CLOSE)
            ->assertMountedActionModalSee('no se pudo leer de la web: Torneos, Foro.')
            ->assertMountedActionModalDontSee('Algún módulo de la web no respondía');

        foreach (['unavailable' => ['forum'], 'modulesUnreadable' => []] as $how => $with) {
            $this->fakeWeb();
            $this->periodTotals->{$how}(...$with);
            $report = $this->generate($report);
            $this->page($report)->mountAction(ClosingActions::CLOSE)->assertMountedActionModalSee('Algún módulo de la web no respondía');
        }

        $this->page($report)->mountAction(ClosingActions::CLOSE)->callMountedAction()->assertNotified('Memoria cerrada');
        $this->assertSame(ReportStatus::Closed, $report->refresh()->status);
    }

    public function test_a_closed_report_reads_the_same_whatever_becomes_of_the_modules(): void
    {
        $this->periodTotals->read('forum.activity', 'Foro', [new PeriodTotalDTO('posts', 'Mensajes', 412)])->failed('surveys.survey', 'Encuestas')->unavailable('activity-report');
        $report = $this->generate($this->report('2026'));
        $report->forceFill(['status' => ReportStatus::Closed])->save();
        $read = fn (): string => $this->text($this->page($report)).$this->sheet($this->printed($report, Edition::Members));
        $before = $read();
        foreach (['Foro', '412', 'Encuestas'] as $said) {
            $this->assertStringContainsString($said, $before);
        }
        $this->assertDoesNotMatchRegularExpression('/regen|genéra|vuelve a|avisa a/iu', $before);

        $this->fakeWeb();
        DB::table('modules')->where('name', 'activity-report')->update(['display_name' => 'Otro nombre']);
        $this->travel(3)->years();

        $this->assertSame($before, $read());
    }

    /**
     * Nobody asked for it then, so it is neither a 0 nor something that failed
     */
    public function test_one_generated_before_there_was_any_says_so_while_it_is_a_draft(): void
    {
        $report = $this->generate($this->report('2026'));
        $report->draft?->forceFill(['internal_life' => null])->save();

        $this->assertStringNotContainsString('ida interna', $this->printed($report, Edition::Members));
        $this->page($report)->assertSee('Esta memoria no lleva vida interna')->assertSee('Regenérala si quieres')
            ->mountAction(ClosingActions::CLOSE)
            ->assertMountedActionModalSee('Se generó antes de que las memorias llevaran vida interna, así que la edición para socios no la tiene.');

        // Nor what became of the figures of a module that does not run
        $report->draft?->forceFill(['inactive_modules' => ['Foro'], 'uninstalled_modules' => ['Reservas']])->save();
        $this->page($report)->assertSee('Foro')->assertDontSee('cifras de vida interna');
        $report->forceFill(['status' => ReportStatus::Closed])->save();
        $this->page($report)->assertSee('Reservas')->assertDontSee('ida interna');

        $report->forceFill(['status' => ReportStatus::Draft])->save();
        $this->page($this->generate($report))->assertDontSee('no lleva vida interna')
            ->mountAction(ClosingActions::CLOSE)->assertMountedActionModalDontSee('llevaran vida interna');
    }

    /**
     * @return Testable<ViewActivityReport>
     */
    private function page(ActivityReportModel $report): Testable
    {
        return Livewire::test(ViewActivityReport::class, ['record' => $report->getKey()]);
    }

    /**
     * @param  Testable<ViewActivityReport>  $page
     */
    private function text(Testable $page): string
    {
        $html = (string) preg_replace('#<(script|style)\b.*?</\1>#s', '', $page->html());

        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));
    }

    private function printed(ActivityReportModel $report, Edition $edition = Edition::External, bool $annex = false): string
    {
        return (string) $this->get(ActivityReportResource::getUrl('print', ['record' => $report, 'edicion' => $edition->value, ...$annex ? ['anexo' => 1] : []]))->assertOk()->getContent();
    }

    private function sheet(string $html): string
    {
        $this->assertSame(1, preg_match('#<article class="sheet">.*</article>#s', $html, $sheet));

        return $sheet[0];
    }
}
