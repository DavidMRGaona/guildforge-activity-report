<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature\Filament;

use Closure;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Application\Services\ReportTextsServiceInterface;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use Modules\ActivityReport\Domain\Texts\Signature;
use Modules\ActivityReport\Domain\Texts\TextSection;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\EditReportTexts;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ViewActivityReport;
use Modules\ActivityReport\Filament\Support\TextsFields;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\ActsWithReportPermissions;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The board writing its own texts in the panel
 */
final class EditReportTextsTest extends ModuleTestCase
{
    use ActsWithReportPermissions;
    use CreatesActivityReports;

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    /** @var Closure(): void */
    private Closure $realKeys;

    protected function setUp(): void
    {
        parent::setUp();

        $this->realKeys = Repeater::fake();
        $this->registerOnAdminPanel([ActivityReportResource::class]);
        $this->actingAs($this->userWith(ActivityReportPermissions::MANAGE));
    }

    public function test_they_are_written_and_read_on_the_page_of_the_report(): void
    {
        $report = $this->report('2026');
        $this->reportPage($report)->assertSee('Todavía no hay ningún texto escrito.')->assertActionVisible('texts');

        $this->page($report)
            ->assertSee('nunca nombres')
            ->fillForm([
                'introduction' => "Primer <b>párrafo</b>.\n\nSegundo.",
                'sections' => [
                    ['title' => 'Bajas y <i>motivos</i>', 'body' => 'Tres por mudanza', 'editions' => ['members']],
                    ['title' => 'Valoración', 'body' => 'Buena', 'editions' => ['external', 'members']],
                ],
                'signature_roles' => [['role' => 'Presidencia'], ['role' => '']],
                'signature_place' => 'Madrid',
                'signature_day' => '2027-01-15',
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(ActivityReportResource::getUrl('view', ['record' => $report]));

        $texts = $this->texts($report);
        $this->assertSame(['Bajas y <i>motivos</i>', 'Valoración'], array_column($texts->sections, 'title'));
        $this->assertSame([false, true, true, true], [$texts->sections[0]->inExternal, $texts->sections[0]->inMembers, $texts->sections[1]->inExternal, $texts->sections[1]->inMembers]);
        $this->assertSame([['Presidencia'], 'Madrid', '2027-01-15', 1], [$texts->signature->roles, $texts->signature->place, $texts->signature->day?->format('Y-m-d'), $texts->revision]);

        $this->reportPage($report)
            ->assertSeeInOrder(['Introducción', 'Primer <b>párrafo</b>.', 'Bajas y <i>motivos</i>', 'Tres por mudanza', 'Solo sale en la edición para socios.', 'Valoración', 'Firma', 'Presidencia', 'Madrid, 15/01/2027', 'El nombre se escribe a mano al firmar.'])
            ->assertDontSeeHtml('<b>párrafo')
            ->assertDontSeeHtml('<i>motivos')
            ->assertSeeHtml('white-space: pre-line; overflow-wrap: anywhere');

        // Opened again it has what was written, in another order if the board wants
        $this->page($report)
            ->assertSchemaStateSet(['introduction' => "Primer <b>párrafo</b>.\n\nSegundo.", 'signature_place' => 'Madrid'])
            ->fillForm(['sections' => [
                ['title' => 'Valoración', 'body' => 'Buena', 'editions' => ['external']],
                ['title' => 'Bajas', 'body' => 'Tres', 'editions' => ['members']],
            ], 'introduction' => ''])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame([null, ['Valoración', 'Bajas'], 2], [$this->texts($report)->introduction, array_column($this->texts($report)->sections, 'title'), $this->texts($report)->revision]);
    }

    public function test_what_cannot_be_is_refused_on_its_field(): void
    {
        $report = $this->report('2026');
        $section = ['title' => 'Balance', 'body' => 'Bien', 'editions' => ['external']];
        $long = static fn (int $most): string => str_repeat('á', $most + 1);

        foreach ([
            [['introduction' => $long(BoardTexts::MAX_INTRODUCTION)], 'introduction'],
            [['sections' => [[...$section, 'title' => '']]], 'sections.0.title'],
            [['sections' => [[...$section, 'title' => $long(TextSection::MAX_TITLE)]]], 'sections.0.title'],
            [['sections' => [$section, [...$section, 'body' => '']]], 'sections.1.body'],
            [['sections' => [[...$section, 'body' => $long(TextSection::MAX_BODY)]]], 'sections.0.body'],
            [['sections' => [[...$section, 'editions' => []]]], 'sections.0.editions'],
            [['sections' => array_fill(0, BoardTexts::MAX_SECTIONS + 1, $section)], 'sections'],
            // What only the domain sees: a title of which nothing is seen, and nobody to sign
            [['sections' => [$section, [...$section, 'title' => "\u{200B}"]]], 'sections.1.title'],
            [['signature_roles' => [['role' => $long(Signature::MAX_ROLE)]]], 'signature_roles.0.role'],
            [['signature_roles' => array_fill(0, Signature::MAX_ROLES + 1, ['role' => 'a'])], 'signature_roles'],
            [['signature_roles' => [['role' => 'a']], 'signature_place' => $long(Signature::MAX_PLACE)], 'signature_place'],
        ] as [$data, $field]) {
            $this->page($report)->fillForm($data)->call('save')->assertHasFormErrors([$field])->assertNoRedirect();
        }
        $this->assertSame(0, $this->texts($report)->revision);
    }

    public function test_a_section_in_no_edition_is_told_so(): void
    {
        $page = $this->page($this->report('2026'))
            ->fillForm(['sections' => [['title' => 'Balance', 'body' => 'Bien', 'editions' => []]]])
            ->call('save');

        $this->assertSame(['Elige al menos una edición.'], $page->errors()->get('data.sections.0.editions'));
    }

    /**
     * The picker of a phone has no way to take a day away
     */
    public function test_the_day_can_be_taken_away_and_without_roles_goes_with_the_place(): void
    {
        $report = $this->report('2026');
        $clear = TestAction::make(TextsFields::CLEAR_DAY)->schemaComponent('signature_day', 'form');
        $this->page($report)
            ->assertSee('Sin ningún cargo no hay firma')
            ->assertDontSee('Quitar la fecha')
            ->fillForm(['signature_roles' => [['role' => 'Presidencia']], 'signature_place' => 'Madrid', 'signature_day' => '2027-01-15'])
            ->assertSee('Quitar la fecha')
            ->callAction($clear)
            ->assertSchemaStateSet(['signature_day' => null, 'signature_place' => 'Madrid'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(['Madrid', null], [$this->texts($report)->signature->place, $this->texts($report)->signature->day]);

        $this->page($report)
            ->fillForm(['introduction' => 'Se guarda igual', 'signature_roles' => [], 'signature_day' => '2027-01-15'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect();
        $this->assertSame(['Se guarda igual', null, null], [$this->texts($report)->introduction, $this->texts($report)->signature->place, $this->texts($report)->signature->day]);
    }

    public function test_leaving_with_something_unsaved_asks_first(): void
    {
        $this->get(ActivityReportResource::getUrl('texts', ['record' => $this->report('2026')]))
            ->assertOk()
            ->assertSee('setUpFilamentUnsavedDataChangesAlert({', false);
    }

    /**
     * Its row really goes, as when somebody else deletes it from the list
     */
    public function test_a_report_deleted_meanwhile_says_so_and_loses_nothing(): void
    {
        $report = $this->report('2026');
        $page = $this->page($report)->fillForm(['introduction' => 'Escrita antes']);
        $this->app->make(ActivityReportServiceInterface::class)->delete($report->id);

        // More than once: the page goes on without its row
        foreach ([1, 2] as $time) {
            $page->call('save')
                ->assertOk()
                ->assertNotified('Esta memoria ya no existe')
                ->assertNoRedirect()
                ->assertSee('Textos y firma de la memoria 2026')
                ->assertSchemaStateSet(['introduction' => 'Escrita antes']);
        }
        $this->page($report)->assertNotFound();
        $this->assertDatabaseCount('activity_report_reports', 0);
        $this->assertDatabaseCount('activity_report_texts', 0);
    }

    /**
     * No browser sends them so
     */
    public function test_a_list_that_is_not_one_is_an_empty_one(): void
    {
        $page = $this->page($this->report('2026'));
        foreach (['data.sections', 'data.signature_roles', 'data.sections.one', 'data.signature_roles.one'] as $path) {
            $page->set($path, 'forged')->assertOk();
        }
    }

    /**
     * As the browser sends them, each section by a key of its own and not by its place
     */
    public function test_what_only_the_service_refuses_shows_on_its_section(): void
    {
        ($this->realKeys)();
        $section = ['title' => 'Balance', 'body' => 'Bien', 'editions' => ['external']];

        $this->page($this->report('2026'))
            ->set('data.sections', ['first' => $section, 'second' => [...$section, 'title' => "\u{200B}"]])
            ->call('save')
            ->assertHasErrors(['data.sections.second.title'])
            ->assertDispatched('form-validation-error');
    }

    public function test_the_second_person_is_told_and_keeps_what_was_written(): void
    {
        $report = $this->report('2026');
        $second = $this->page($report);
        $this->page($report)->fillForm(['introduction' => 'De la primera'])->call('save');

        $second->fillForm(['introduction' => 'De la segunda'])
            ->call('save')
            ->assertNotified('No se ha guardado: otra persona ha cambiado los textos')
            ->assertNoRedirect()
            ->assertSchemaStateSet(['introduction' => 'De la segunda']);
        $this->assertSame('De la primera', $this->texts($report)->introduction);
    }

    public function test_a_report_that_stopped_being_a_draft_says_so_and_loses_nothing(): void
    {
        $report = $this->report('2026');

        foreach ([[ReportStatus::Generating, 'No se ha guardado: la memoria se está generando'], [ReportStatus::Closed, 'No se ha guardado: la memoria está cerrada']] as [$status, $text]) {
            $report->forceFill(['status' => ReportStatus::Draft])->save();
            $page = $this->page($report)->fillForm(['introduction' => 'Escrita antes']);
            $report->forceFill(['status' => $status])->save();

            $page->call('save')->assertNotified($text)->assertNoRedirect()->assertSchemaStateSet(['introduction' => 'Escrita antes']);
            $this->page($report)->assertForbidden();
            $this->reportPage($report)->assertActionHidden('texts');
        }
        $this->assertTrue($this->texts($report)->isEmpty());
    }

    public function test_only_with_the_permission_checked_when_saving_too(): void
    {
        $report = $this->report('2026');
        $page = $this->page($report)->fillForm(['introduction' => 'Sin permiso']);

        $this->actingAs($this->userWith());
        $page->call('save')->assertForbidden();
        $this->page($report)->assertForbidden();
        $this->assertTrue($this->texts($report)->isEmpty());
    }

    private function texts(ActivityReportModel $report): BoardTexts
    {
        return $this->app->make(ReportTextsServiceInterface::class)->of($report->id);
    }

    /**
     * @return Testable<EditReportTexts>
     */
    private function page(ActivityReportModel $report): Testable
    {
        return Livewire::test(EditReportTexts::class, ['record' => $report->getKey()]);
    }

    /**
     * @return Testable<ViewActivityReport>
     */
    private function reportPage(ActivityReportModel $report): Testable
    {
        return Livewire::test(ViewActivityReport::class, ['record' => $report->getKey()]);
    }
}
