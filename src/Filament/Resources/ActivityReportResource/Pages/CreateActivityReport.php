<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Modules\ActivityReport\Application\DTOs\ActivityReportDataDTO;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Domain\Exceptions\UnusableSettingsException;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Support\ReportGuides;
use Modules\ActivityReport\Filament\Support\ReportTexts;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

final class CreateActivityReport extends CreateRecord
{
    use HasKnowledgeGuideAction;
    use SavesThroughReportService;

    protected static string $resource = ActivityReportResource::class;

    // One report a year: «create another» would only offer the same period again
    protected static bool $canCreateAnother = false;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction(ReportGuides::PREPARE)]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $id = '';

        try {
            $this->saveThroughService($data, static function (ActivityReportDataDTO $report) use (&$id): void {
                $id = app(ActivityReportServiceInterface::class)->create($report)->id;
            });
        } catch (UnusableSettingsException) {
            Notification::make()->danger()->persistent()->title(ReportTexts::text('create_refused'))->body(ReportTexts::text('create_refused_help'))->send();

            throw new Halt;
        }

        return ActivityReportModel::query()->findOrFail($id);
    }
}
