<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Modules\ActivityReport\Application\Services\ReportTextsServiceInterface;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\InvalidTextsException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Exceptions\TextsChangedException;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Support\DraftTexts;
use Modules\ActivityReport\Filament\Support\ReportGuides;
use Modules\ActivityReport\Filament\Support\TextsFields;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

/**
 * The introduction, the sections and who signs, all at once. Opened only for a draft. Whatever happens
 * while it is open, what is written stays on the screen and a notice says why it was not saved, also when
 * the report is deleted: the page goes on without its row.
 */
final class EditReportTexts extends EditRecord
{
    use HasKnowledgeGuideAction;

    #[Locked]
    public string $reportId = '';

    #[Locked]
    public string $fiscalYear = '';

    protected static string $resource = ActivityReportResource::class;

    /** Several texts, written slowly: leaving with any unsaved asks first */
    protected ?bool $hasUnsavedDataChangesAlert = true;

    public function getTitle(): string
    {
        return DraftTexts::text('texts.title', ['year' => $this->fiscalYear]);
    }

    public function getBreadcrumb(): string
    {
        return DraftTexts::text('texts.breadcrumb');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components(TextsFields::all());
    }

    /**
     * A list that is not one, or with something in it that is no item, comes from no browser: Filament would
     * break drawing it
     */
    #[Unexposed]
    public function updated(): void
    {
        $data = is_array($this->data) ? $this->data : [];

        foreach (TextsFields::LISTS as $list) {
            $data[$list] = array_filter(is_array($data[$list] ?? null) ? $data[$list] : [], is_array(...));
        }

        $this->data = $data;
    }

    /**
     * @return array<class-string>
     */
    public function getRelationManagers(): array
    {
        return [];
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction(ReportGuides::PREPARE)]);
    }

    protected function getRedirectUrl(): string
    {
        return ActivityReportResource::getUrl('view', ['record' => $this->getRecord()]);
    }

    /**
     * On every request only the permission: a 403 would take away what is written and not say why
     * (EditActivityReport). The service refuses what is no longer a draft.
     */
    protected function authorizeAccess(): void
    {
        abort_unless(ActivityReportResource::canViewAny(), 403);
    }

    protected function beforeFill(): void
    {
        $report = $this->getRecord();
        abort_unless($report instanceof ActivityReportModel && ActivityReportResource::canEdit($report), 403);

        $this->reportId = $report->id;
        $this->fiscalYear = $report->fiscal_year;
    }

    /**
     * Filament answers a 404 once the row is gone, and what is written would be lost with it
     */
    protected function resolveRecordPropertyFromLivewire(): void
    {
        if ($this->reportId === '' || ActivityReportModel::query()->whereKey($this->reportId)->exists()) {
            parent::resolveRecordPropertyFromLivewire();

            return;
        }

        $this->record = new ActivityReportModel;
        $this->hasResolvedRecordForRequest = true;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return TextsFields::fill(resolve(ReportTextsServiceInterface::class)->of($this->reportId));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            resolve(ReportTextsServiceInterface::class)->save($this->reportId, TextsFields::revision($data), TextsFields::read($data));
        } catch (InvalidTextsException $refused) {
            // As Filament does with its own rules: the field may be out of sight
            $this->dispatch('form-validation-error', livewireId: $this->getId());

            throw ValidationException::withMessages(['data.'.TextsFields::about($refused, $this->data ?? []) => TextsFields::problem($refused->problem)]);
        } catch (TextsChangedException) {
            $this->refuse('changed');
        } catch (ReportLockedException $refused) {
            $this->refuse($refused->status === ReportStatus::Generating ? 'generating' : 'closed');
        } catch (ActivityReportNotFoundException) {
            $this->refuse('gone');
        }

        return $record;
    }

    private function refuse(string $why): never
    {
        Notification::make()->danger()->persistent()->title(DraftTexts::text('texts.refused.'.$why))->body(DraftTexts::text('texts.refused.'.$why.'_help'))->send();

        throw new Halt;
    }
}
