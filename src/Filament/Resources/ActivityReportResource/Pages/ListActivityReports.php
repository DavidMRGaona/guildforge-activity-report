<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Str;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Support\ReportGuides;

final class ListActivityReports extends ListRecords
{
    use ExplainsRefusedDeletion;
    use HasKnowledgeGuideAction;

    protected static string $resource = ActivityReportResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([CreateAction::make(), $this->knowledgeGuideAction(ReportGuides::PREPARE)]);
    }

    /**
     * @param  array<array-key, mixed>  $context
     */
    protected function deletedReportId(array $context): ?string
    {
        $key = $context['recordKey'] ?? null;

        // Sent by the browser: PostgreSQL refuses to compare anything else with a uuid
        return is_string($key) && Str::isUuid($key) ? $key : null;
    }
}
