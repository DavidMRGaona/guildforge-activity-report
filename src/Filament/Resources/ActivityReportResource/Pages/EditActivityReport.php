<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Modules\ActivityReport\Application\DTOs\ActivityReportDataDTO;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Support\ReportTexts;

/**
 * Only a draft: the policy refuses the page, and saving it, for any other
 */
final class EditActivityReport extends EditRecord
{
    use SavesThroughReportService;

    protected static string $resource = ActivityReportResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [ActivityReportResource::deleteAction()];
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
            Notification::make()->danger()->title(ReportTexts::text('edit_refused'))->send();

            throw new Halt;
        }

        return $record->refresh();
    }
}
