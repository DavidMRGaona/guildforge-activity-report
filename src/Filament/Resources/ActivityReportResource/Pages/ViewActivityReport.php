<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Impersonation\ReadsOnly;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\On;
use Modules\ActivityReport\Application\Services\ReportClosingServiceInterface;
use Modules\ActivityReport\Domain\Closing\ClosingBlocker;
use Modules\ActivityReport\Domain\Closing\ClosingProspect;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\RelationManagers\ActivitiesRelationManager;
use Modules\ActivityReport\Filament\Support\ClosingActions;
use Modules\ActivityReport\Filament\Support\DraftTexts;
use Modules\ActivityReport\Filament\Support\EditionSheet;
use Modules\ActivityReport\Filament\Support\EditionSpreadsheet;
use Modules\ActivityReport\Filament\Support\GenerateAction;
use Modules\ActivityReport\Filament\Support\ReportGuides;
use Modules\ActivityReport\Filament\Support\ReportOverview;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

/**
 * A report as it is, in any status: it is generated from here and its activities are read here
 */
final class ViewActivityReport extends ViewRecord
{
    use ExplainsRefusedDeletion;
    use HasKnowledgeGuideAction;

    protected static string $resource = ActivityReportResource::class;

    /** As it stands in this request: what the dialog says and its version are of one reading */
    private ?ClosingProspect $closing = null;

    public function getTitle(): string
    {
        $report = $this->getRecord();

        return DraftTexts::text('view_title', ['year' => $report instanceof ActivityReportModel ? $report->fiscal_year : '']);
    }

    public function infolist(Schema $schema): Schema
    {
        $report = $this->getRecord();

        return $schema->columns(1)->components($report instanceof ActivityReportModel ? ReportOverview::of($report) : []);
    }

    /**
     * The board wrote about an activity in the table below: its figures are read again
     */
    #[On(ActivitiesRelationManager::REVIEWED)]
    #[ReadsOnly]
    public function readAgain(): void {}

    /**
     * What closing it now would freeze
     */
    #[Unexposed]
    public function closingProspect(): ClosingProspect
    {
        return $this->closing ??= resolve(ReportClosingServiceInterface::class)->prospect((string) $this->getRecord()->getKey());
    }

    /**
     * @return array<Action|ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([
            GenerateAction::make(),
            Action::make('texts')
                ->label(DraftTexts::text('texts.edit'))
                ->icon('heroicon-o-pencil-square')
                ->color('gray')
                ->visible(fn (): bool => ActivityReportResource::canEdit($this->getRecord()))
                ->url(fn (): string => ActivityReportResource::getUrl('texts', ['record' => $this->getRecord()])),
            Action::make('print')
                ->label(EditionSheet::text('action'))
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->visible(fn (): bool => $this->periodBlocker() !== ClosingBlocker::NeverGenerated)
                ->disabled(fn (): bool => $this->periodBlocker() instanceof ClosingBlocker)
                ->tooltip(fn (): ?string => $this->periodBlocker() === ClosingBlocker::PeriodChanged ? EditionSheet::text('period_changed') : null)
                ->url(fn (): string => ActivityReportResource::getUrl('print', ['record' => $this->getRecord()])),
            Action::make('spreadsheet')
                ->label(EditionSpreadsheet::text('action'))
                ->icon('heroicon-o-table-cells')
                ->color('gray')
                ->visible(fn (): bool => $this->periodBlocker() !== ClosingBlocker::NeverGenerated)
                ->disabled(fn (): bool => $this->periodBlocker() instanceof ClosingBlocker)
                ->tooltip(fn (): ?string => $this->periodBlocker() === ClosingBlocker::PeriodChanged ? EditionSpreadsheet::text('period_changed') : null)
                ->modalHeading(EditionSpreadsheet::text('heading'))
                ->modalDescription(EditionSpreadsheet::text('description'))
                ->modalContent($this->spreadsheetForm(...))
                ->modalWidth(Width::Large)
                // The form of the content sends itself: nothing runs here, so it works while an administrator only looks.
                // Browsers drop a form within another, and with it the address.
                ->formWrapper(false)
                ->modalSubmitAction(false)
                ->modalCancelAction(false),
            ClosingActions::close(),
            ClosingActions::reopen(),
            ActionGroup::make([
                EditAction::make()->label(DraftTexts::text('actions.edit_period')),
                ActivityReportResource::deleteAction(),
            ]),
            // What is left to do with it
            $this->knowledgeGuideAction($this->isClosed() ? ReportGuides::CLOSE_AND_PRESENT : ReportGuides::PREPARE),
        ]);
    }

    private function spreadsheetForm(): View
    {
        /** @var view-string $view */
        $view = 'activity-report::filament.spreadsheet-form';

        return view($view, ['address' => ActivityReportResource::getUrl('spreadsheet', ['record' => $this->getRecord()])]);
    }

    private function isClosed(): bool
    {
        $report = $this->getRecord();

        return $report instanceof ActivityReportModel && $report->status === ReportStatus::Closed;
    }

    private function periodBlocker(): ?ClosingBlocker
    {
        $report = $this->getRecord();

        return $report instanceof ActivityReportModel ? $report->periodBlocker() : ClosingBlocker::NeverGenerated;
    }

    /**
     * @param  array<array-key, mixed>  $context
     */
    protected function deletedReportId(array $context): string
    {
        return (string) $this->getRecord()->getKey();
    }
}
