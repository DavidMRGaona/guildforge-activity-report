<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages;

use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Modules\ActivityReport\Application\Services\ReportTextsServiceInterface;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\InvalidTextsException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Exceptions\TextsChangedException;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Support\DraftTexts;
use Modules\ActivityReport\Filament\Support\TextsFields;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

/**
 * The introduction, the sections and who signs, all at once. Opened only for a draft. Whatever happens
 * while it is open, what is written stays on the screen and a notice says why it was not saved.
 */
final class EditReportTexts extends EditRecord
{
    protected static string $resource = ActivityReportResource::class;

    public function getTitle(): string
    {
        $report = $this->getRecord();

        return DraftTexts::text('texts.title', ['year' => $report instanceof ActivityReportModel ? $report->fiscal_year : '']);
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
     * @return array<class-string>
     */
    public function getRelationManagers(): array
    {
        return [];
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
        abort_unless(ActivityReportResource::canEdit($this->getRecord()), 403);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return TextsFields::fill(resolve(ReportTextsServiceInterface::class)->of((string) $this->getRecord()->getKey()));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            resolve(ReportTextsServiceInterface::class)->save((string) $record->getKey(), TextsFields::revision($data), TextsFields::read($data));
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
