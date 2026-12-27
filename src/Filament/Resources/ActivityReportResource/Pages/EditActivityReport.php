<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Modules\ActivityReport\Application\DTOs\ActivityReportDataDTO;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Support\ReportGuides;
use Modules\ActivityReport\Filament\Support\ReportTexts;

/**
 * Opened only for a draft. If it stops being one, or is deleted, while the page is open, nothing
 * is saved and a notice says why; losing the permission is refused as anywhere else.
 */
final class EditActivityReport extends EditRecord
{
    use ExplainsRefusedDeletion;
    use HasKnowledgeGuideAction;
    use SavesThroughReportService;

    protected static string $resource = ActivityReportResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([ActivityReportResource::deleteAction(), $this->knowledgeGuideAction(ReportGuides::PREPARE)]);
    }

    /**
     * The activities are looked at on the page of the report, not next to its period
     *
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
     * Asked on opening the page and again on every request, so only the permission: a 403 would
     * not say that the report is no longer a draft. Opening it needs a draft (beforeFill), and
     * saving it is refused by the service.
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
     * @param  array<array-key, mixed>  $context
     */
    protected function deletedReportId(array $context): string
    {
        return (string) $this->getRecord()->getKey();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            $this->saveThroughService($data, static function (ActivityReportDataDTO $report) use ($record): void {
                app(ActivityReportServiceInterface::class)->update((string) $record->getKey(), $report);
            });
        } catch (ReportLockedException) {
            $this->refuse();
        } catch (ActivityReportNotFoundException) {
            // Somebody else deleted it meanwhile: there is no page to stay on
            $this->redirect(ActivityReportResource::getUrl('index'));
            $this->refuse();
        }

        return $record->refresh();
    }

    private function refuse(): never
    {
        Notification::make()->danger()->title(ReportTexts::text('edit_refused'))->send();

        throw new Halt;
    }
}
