<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature\Filament;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Clusters\SettingsCluster;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Testing\TestAction;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\ActivityReport\ActivityReportServiceProvider;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use Modules\ActivityReport\Filament\Pages\ActivityReportSettingsPage;
use Modules\ActivityReport\Filament\Support\DraftTexts;
use Modules\ActivityReport\Tests\Support\ActsWithReportPermissions;
use Modules\ActivityReport\Tests\Support\WritesReportSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Configuración → Memoria de actividades»
 */
final class ActivityReportSettingsPageTest extends ModuleTestCase
{
    use ActsWithReportPermissions;
    use WritesReportSettings;

    private const array DEFAULTS = ['age_bands' => [0, 14, 31], 'fiscal_year_start_month' => 1, 'introduction' => null];

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel(pages: [ActivityReportSettingsPage::class]);
        $this->actingAs($this->userWith(ActivityReportPermissions::MANAGE));
    }

    public function test_it_sits_in_the_settings_cluster_in_its_own_slot(): void
    {
        $this->assertSame(SettingsCluster::class, ActivityReportSettingsPage::getCluster());
        $this->assertSame(129, ActivityReportSettingsPage::getNavigationSort());
        $this->assertSame('Memoria de actividades', ActivityReportSettingsPage::getNavigationLabel());
        $provider = new ActivityReportServiceProvider($this->app);
        $this->assertSame(ActivityReportSettingsPage::class, $provider->getSettingsPage());
        $this->assertContains(ActivityReportSettingsPage::class, $provider->registerFilamentPages());
    }

    public function test_only_whoever_manages_the_reports_opens_it(): void
    {
        $this->get(ActivityReportSettingsPage::getUrl())->assertOk();

        // What opens the settings of the site, or of the modules, does not open this one
        $this->actingAs($this->userWith('settings.manage', 'modules.configure'));
        $this->get(ActivityReportSettingsPage::getUrl())->assertForbidden();
        Livewire::test(ActivityReportSettingsPage::class)->assertForbidden();
    }

    public function test_whoever_loses_the_permission_with_the_page_open_changes_nothing(): void
    {
        $user = $this->userWith(ActivityReportPermissions::MANAGE);
        $this->actingAs($user);
        $page = $this->page()->fillForm(['start_month' => 9]);

        $user->roles()->each(static fn (RoleModel $role) => $role->permissions()->where('key', ActivityReportPermissions::MANAGE)->detach());
        $this->app->make(AuthorizationServiceInterface::class)->invalidateCache();

        $page->call('save')->assertForbidden();
        $this->assertNull($this->storedSettings());
    }

    public function test_it_starts_with_the_defaults_and_says_how_the_bands_turn_out(): void
    {
        $page = $this->page()->assertFormSet(['start_month' => 1, 'introduction' => null]);
        $page->assertSeeInOrder(['Así quedan', 'Hasta 13 años', 'De 14 a 30 años', '31 años o más']);
        $page
            ->assertDontSee('Los ajustes guardados no valen')
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Ajustes guardados');

        $this->assertSame(self::DEFAULTS, $this->storedSettings());
    }

    public function test_everything_is_saved_and_shown_again(): void
    {
        $page = $this->page()
            ->set('data.ages', $this->ages('65', '18'))
            ->assertSee('Hasta 17 años')
            ->assertSee('De 18 a 64 años')
            ->assertSee('65 años o más')
            ->fillForm(['start_month' => 9, 'introduction' => "  Somos una asociación.\u{200B}  "])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Ajustes guardados')
            ->assertFormSet(['introduction' => 'Somos una asociación.']);

        $this->assertSame(['age_bands' => [0, 18, 65], 'fiscal_year_start_month' => 9, 'introduction' => 'Somos una asociación.'], $this->storedSettings());

        // Again from the same page
        $page->fillForm(['start_month' => 10])->call('save')->assertNotified('Ajustes guardados');
        $this->assertSame(10, $this->storedSetting('fiscal_year_start_month'));
    }

    public function test_a_band_of_a_single_age_is_said_as_one(): void
    {
        $this->page()
            ->set('data.ages', $this->ages('17', '18'))
            ->assertSee('Hasta 16 años')
            ->assertSee('17 años')
            ->assertSee('18 años o más')
            ->assertDontSee('De 17 a 17 años');

        $this->assertSame(['17 años', '1 año'], [DraftTexts::ageBand(17, 17), DraftTexts::ageBand(1, 1)]);
    }

    public function test_taking_a_band_away_says_at_once_how_the_rest_turn_out(): void
    {
        $page = $this->page()->set('data.ages', $this->ages('14', '31'));

        $page->callAction(TestAction::make('delete')->schemaComponent('ages')->arguments(['item' => 'item-0']))
            ->assertSee('Hasta 30 años')
            ->assertDontSee('De 14 a 30 años');
    }

    public function test_without_ages_there_is_a_single_band(): void
    {
        $this->page()->set('data.ages', [])->assertSee('Todas las edades')->call('save')->assertHasNoFormErrors();

        $this->assertSame([0], $this->storedSetting('age_bands'));
    }

    /**
     * @param  list<string>  $ages
     */
    #[DataProvider('agesThatCannotBe')]
    public function test_ages_that_cannot_be_are_refused_on_the_server(array $ages, string $field): void
    {
        $written = $this->ages(...$ages);

        $this->page()->set('data.ages', $written)->call('save')->assertHasErrors([str_replace('*', (string) array_key_last($written), $field)]);

        $this->assertNull($this->storedSettings());
    }

    /**
     * @return array<string, array{list<string>, string}>
     */
    public static function agesThatCannotBe(): array
    {
        return [
            'the same twice' => [['14', '14'], 'data.ages'],
            '0, which is there already' => [['0'], 'data.ages.*.age'],
            'below 0' => [['-4'], 'data.ages.*.age'],
            'past 100' => [['101'], 'data.ages.*.age'],
            'half a year' => [['14.5'], 'data.ages.*.age'],
            'words' => [['catorce'], 'data.ages.*.age'],
            'blank' => [[''], 'data.ages.*.age'],
            'a sixth band' => [['10', '20', '30', '40', '50'], 'data.ages'],
        ];
    }

    public function test_the_same_age_twice_says_what_is_wrong(): void
    {
        $this->page()
            ->set('data.ages', $this->ages('14', '14'))
            ->call('save')
            ->assertHasErrors(['data.ages' => 'Escribe edades distintas, entre 1 y 100.'])
            ->assertDispatched('form-validation-error');
    }

    public function test_the_month_and_the_introduction_are_checked_on_the_server(): void
    {
        $this->page()->set('data.start_month', 13)->call('save')->assertHasErrors(['data.start_month']);
        $this->page()->set('data.start_month', '')->call('save')->assertHasErrors(['data.start_month']);
        $this->page()->set('data.introduction', str_repeat('a', BoardTexts::MAX_INTRODUCTION + 1))->call('save')->assertHasErrors(['data.introduction']);

        $this->assertNull($this->storedSettings());
    }

    public function test_a_list_no_browser_sends_breaks_nothing(): void
    {
        foreach (['no list', ['a' => 'no item']] as $forged) {
            $this->page()->set('data.ages', $forged)->assertOk()->assertSee('Todas las edades');
        }
    }

    public function test_a_page_left_open_undoes_nothing_somebody_else_saved_meanwhile(): void
    {
        $page = $this->page();
        $this->page()->fillForm(['start_month' => 9])->call('save');

        $page->fillForm(['introduction' => 'Otra'])->call('save')
            ->assertNotified('No se ha guardado: otra persona ha cambiado los ajustes')
            ->assertFormSet(['introduction' => 'Otra']);

        $this->assertSame([9, null], [$this->storedSetting('fiscal_year_start_month'), $this->storedSetting('introduction')]);
    }

    public function test_the_browser_does_not_say_which_settings_it_had_in_front(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        $this->page()->set('version', hash('sha256', ''));
    }

    public function test_settings_that_are_no_good_are_said_and_mended_by_saving(): void
    {
        $this->storeSettings(['age_bands' => [0, 31, 14], 'fiscal_year_start_month' => 9, 'introduction' => 'Hola']);

        $page = $this->page()
            ->assertSee('Los ajustes guardados no valen')
            ->assertFormSet(['start_month' => 9, 'introduction' => 'Hola']);
        $page->assertSeeInOrder(['Hasta 13 años', 'De 14 a 30 años', '31 años o más']);
        $page
            ->call('save')
            ->assertNotified('Ajustes guardados')
            ->assertDontSee('Los ajustes guardados no valen');

        $this->assertSame(['age_bands' => [0, 14, 31], 'fiscal_year_start_month' => 9, 'introduction' => 'Hola'], $this->storedSettings());
    }

    public function test_a_read_only_impersonation_changes_nothing(): void
    {
        $target = $this->userWith(ActivityReportPermissions::MANAGE);
        $target->forceFill(['name' => 'Marta Ejemplo', 'display_name' => 'Marta'])->save();
        $this->actingAs($target);
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $target, ImpersonationMode::ReadOnly, 'log-id');

        $this->page()
            ->assertOk()
            ->fillForm(['start_month' => 9])
            ->call('save')
            ->assertNotified(__('filament.impersonation_read_only.refused', ['name' => 'Marta']));

        $this->assertNull($this->storedSettings());
    }

    public function test_it_asks_not_to_name_anybody_and_says_when_a_change_counts(): void
    {
        $this->page()
            ->assertSee('Evita nombrar a personas.')
            ->assertSee('Lo ya generado y lo cerrado se queda como está.')
            ->assertSee('Solo hay tramos si la web lleva un registro de socios')
            ->assertSee('Estas cifras salen también en la edición para entidades externas.');
    }

    /**
     * @return Testable<ActivityReportSettingsPage>
     */
    private function page(): Testable
    {
        return Livewire::test(ActivityReportSettingsPage::class);
    }

    /**
     * As the browser keeps the items of the list
     *
     * @return array<string, array{age: string}>
     */
    private function ages(string ...$ages): array
    {
        $items = [];

        foreach (array_values($ages) as $place => $age) {
            $items["item-{$place}"] = ['age' => $age];
        }

        return $items;
    }
}
