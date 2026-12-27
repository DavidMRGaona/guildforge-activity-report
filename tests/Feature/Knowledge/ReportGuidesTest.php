<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature\Knowledge;

use App\Application\Knowledge\Services\KnowledgeQueryServiceInterface;
use App\Domain\Knowledge\Enums\GuideAudience;
use App\Domain\Knowledge\ValueObjects\GuideId;
use App\Filament\Pages\KnowledgeBasePage;
use Livewire\Livewire;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Filament\Pages\ActivityReportSettingsPage;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\CreateActivityReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\EditActivityReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\EditReportTexts;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ListActivityReports;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ViewActivityReport;
use Modules\ActivityReport\Filament\Support\ReportGuides;
use Modules\ActivityReport\Tests\Support\ActsWithReportPermissions;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Who sees the guides, the button that opens them, and that they name the buttons as the panel does
 */
final class ReportGuidesTest extends ModuleTestCase
{
    use ActsWithReportPermissions;
    use CreatesActivityReports;

    private const array GUIDES = [ReportGuides::PREPARE, ReportGuides::CLOSE_AND_PRESENT];

    /** What is in bold and comes from Filament, from the core or from another module */
    private const array NAMES_OF_OTHERS = [
        'Asociación', 'Configuración', 'Roles', 'Crear memoria de actividades', 'Crear', 'Guardar cambios', 'Borrar', '⋯',
        // The state of a booking of the venue
        'Completada',
    ];

    /** What is in bold only to stand out */
    private const array EMPHASIS = [
        '0', 'En las cifras y en los precios, una casilla en blanco es algo que no se sabe', 'Al copiarla, déjala también en blanco', 'Gratuito es un 0', 'La suma de asistentes', 'Falta una actividad', 'No puedes cambiar nada',
        'Imprimir y Hoja de cálculo están apagados', 'No ves Imprimir ni Hoja de cálculo', 'Sale "Borrador" en el papel', 'Has cerrado sin querer',
    ];

    private const int WORDS_OF_A_NOTICE = 4;

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([ActivityReportResource::class], [ActivityReportSettingsPage::class]);
        $this->artisanCommand('knowledge:sync')->assertSuccessful()->run();
    }

    public function test_guides_are_valid(): void
    {
        $this->assertModuleKnowledgeGuidesAreValid('activity-report');
    }

    public function test_only_whoever_manages_the_reports_reads_them(): void
    {
        foreach (self::GUIDES as $id) {
            $guide = $this->guides()->guide($this->userWith(ActivityReportPermissions::MANAGE), GuideAudience::Panel, GuideId::fromString($id));
            $this->assertNotNull($guide, $id);
            $this->assertSame('association', $guide->category->id);
            foreach (['[[', '{{', '[!'] as $raw) {
                $this->assertStringNotContainsString($raw, $guide->html, $id);
            }

            $this->assertNull($this->guides()->guide($this->userWith(), GuideAudience::Panel, GuideId::fromString($id)), $id);
        }
    }

    public function test_each_page_opens_its_guide(): void
    {
        $this->actingAs($this->userWith(ActivityReportPermissions::MANAGE));
        $draft = $this->report('2026');
        $closed = $this->report('2025', status: ReportStatus::Closed);

        foreach ([
            [ListActivityReports::class, [], ReportGuides::PREPARE],
            [CreateActivityReport::class, [], ReportGuides::PREPARE],
            [EditActivityReport::class, ['record' => $draft->id], ReportGuides::PREPARE],
            [EditReportTexts::class, ['record' => $draft->id], ReportGuides::PREPARE],
            [ViewActivityReport::class, ['record' => $draft->id], ReportGuides::PREPARE],
            [ViewActivityReport::class, ['record' => $closed->id], ReportGuides::CLOSE_AND_PRESENT],
            [ActivityReportSettingsPage::class, [], ReportGuides::PREPARE],
        ] as [$page, $parameters, $guide]) {
            Livewire::test($page, $parameters)
                ->assertActionVisible('contextualHelp')
                ->assertActionHasUrl('contextualHelp', KnowledgeBasePage::getUrl(['guia' => $guide]));
        }
    }

    /**
     * A button that changes its name, and not in the guide, leaves whoever reads it looking for one that is
     * not there
     */
    public function test_what_is_in_bold_is_written_as_in_the_panel(): void
    {
        $texts = $this->flatten((array) trans('activity-report::messages', locale: 'es'));

        foreach (self::GUIDES as $id) {
            $body = (string) file_get_contents(__DIR__.'/../../../resources/knowledge/es/panel/'.str_replace('activity-report.panel.', '', $id).'.md');
            preg_match_all('/\*\*(.+?)\*\*/', $body, $bold);
            $this->assertNotEmpty($bold[1]);

            foreach (array_unique($bold[1]) as $name) {
                $written = mb_trim($name, '"…');
                $this->assertTrue(
                    in_array($name, self::NAMES_OF_OTHERS, true) || in_array($name, self::EMPHASIS, true) || in_array($written, $texts, true)
                    // A notice is quoted in part, and one short name would be found inside any sentence
                    || (count(explode(' ', $written)) >= self::WORDS_OF_A_NOTICE && array_any($texts, static fn (string $text): bool => mb_stripos($text, $written) !== false)),
                    "{$id}: {$name}",
                );
            }
        }
    }

    public function test_their_quotes_are_straight_and_there_are_no_semicolons(): void
    {
        foreach (glob(__DIR__.'/../../../resources/knowledge/es/panel/*.md') ?: [] as $file) {
            $this->assertDoesNotMatchRegularExpression('/[«»“”;]/u', (string) file_get_contents($file), basename($file));
        }
    }

    /**
     * Without how many there are, nor what a notice names after a colon
     *
     * @param  array<array-key, mixed>  $texts
     * @return list<string>
     */
    private function flatten(array $texts): array
    {
        $flat = [];
        array_walk_recursive($texts, static function (mixed $text) use (&$flat): void {
            $text = is_string($text) ? str_replace(':count ', '', $text) : '';
            $flat[] = $text;
            $flat[] = (string) preg_replace('/: :\w+$/', '', $text);
        });

        return $flat;
    }

    private function guides(): KnowledgeQueryServiceInterface
    {
        return $this->app->make(KnowledgeQueryServiceInterface::class);
    }
}
