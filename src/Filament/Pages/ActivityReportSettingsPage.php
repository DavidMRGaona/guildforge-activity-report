<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Pages;

use App\Filament\Clusters\SettingsCluster;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Concerns\SafeModuleNavigation;
use Filament\Actions\Action;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Modules\ActivityReport\Application\DTOs\EditableSettingsDTO;
use Modules\ActivityReport\Application\Services\ReportSettingsServiceInterface;
use Modules\ActivityReport\Domain\Exceptions\InvalidSettingsException;
use Modules\ActivityReport\Domain\Exceptions\SettingsChangedException;
use Modules\ActivityReport\Filament\Support\ReportGuides;
use Modules\ActivityReport\Filament\Support\SettingsFields;

/**
 * «Configuración → Memoria de actividades», with the permission of the reports
 *
 * @property Schema $form
 */
final class ActivityReportSettingsPage extends Page implements HasForms
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithForms;
    use SafeModuleNavigation;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-chart-bar';

    protected static ?string $cluster = SettingsCluster::class;

    protected static ?int $navigationSort = 129;

    protected static ?string $slug = 'memoria-de-actividades';

    protected string $view = 'filament.pages.simple-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** Of the settings in front: nobody writes over others they have not seen */
    #[Locked]
    public string $version = '';

    /** Whether what is stored is no good, which is said until it is saved again */
    #[Locked]
    public bool $isBroken = false;

    public static function getNavigationLabel(): string
    {
        return SettingsFields::text('navigation');
    }

    public function getTitle(): string
    {
        return SettingsFields::text('title');
    }

    public static function canAccess(): bool
    {
        return self::userCan(ActivityReportPermissions::MANAGE);
    }

    public function mount(ReportSettingsServiceInterface $settings): void
    {
        $this->show($settings->forEditing());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components(SettingsFields::all(fn (): bool => $this->isBroken));
    }

    /**
     * A list that is not one comes from no browser: Filament would break drawing it
     */
    #[Unexposed]
    public function updated(): void
    {
        $ages = $this->data[SettingsFields::AGES] ?? null;
        $this->data = [...$this->data ?? [], SettingsFields::AGES => array_filter(is_array($ages) ? $ages : [], is_array(...))];
    }

    public function save(ReportSettingsServiceInterface $settings): void
    {
        // Livewire methods can be called without the page's button
        abort_unless(self::canAccess(), 403);

        try {
            $settings->save(SettingsFields::read($this->form->getState()), $this->version);
        } catch (InvalidSettingsException $refused) {
            // As Filament does with its own rules: the field may be out of sight
            $this->dispatch('form-validation-error', livewireId: $this->getId());

            throw ValidationException::withMessages(['data.'.SettingsFields::about($refused->problem) => SettingsFields::problem($refused->problem)]);
        } catch (SettingsChangedException) {
            Notification::make()->danger()->persistent()->title(SettingsFields::text('changed'))->body(SettingsFields::text('changed_help'))->send();

            return;
        }

        $this->show($settings->forEditing());
        Notification::make()->success()->title(SettingsFields::text('saved'))->send();
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [Action::make('save')->label((string) __('common.save'))->submit('save')];
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction(ReportGuides::PREPARE)]);
    }

    private function show(EditableSettingsDTO $editable): void
    {
        $this->version = $editable->version;
        $this->isBroken = ! $editable->isUsable;
        $this->form->fill(SettingsFields::fill($editable->settings));
    }
}
