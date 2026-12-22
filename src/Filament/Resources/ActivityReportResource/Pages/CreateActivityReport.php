<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Modules\ActivityReport\Application\DTOs\ActivityReportDataDTO;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

final class CreateActivityReport extends CreateRecord
{
    use SavesThroughReportService;

    protected static string $resource = ActivityReportResource::class;

    // One report a year: «create another» would only offer the same period again
    protected static bool $canCreateAnother = false;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $id = '';
        $this->saveThroughService($data, static function (ActivityReportDataDTO $report) use (&$id): void {
            $id = app(ActivityReportServiceInterface::class)->create($report)->id;
        });

        return ActivityReportModel::query()->findOrFail($id);
    }
}
