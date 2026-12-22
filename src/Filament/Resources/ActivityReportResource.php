<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Resources;

use App\Filament\Actions\RowDetailsAction;
use App\Filament\Resources\BaseResource;
use App\Filament\Support\PanelNavigationGroup;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\CreateActivityReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\EditActivityReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ListActivityReports;
use Modules\ActivityReport\Filament\Support\ReportFields;
use Modules\ActivityReport\Filament\Support\ReportTexts;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

/**
 * «Asociación → Memorias de actividades»: seen and written with `activity-report.manage`
 * (ActivityReportPolicy). Every write goes through ActivityReportServiceInterface.
 */
final class ActivityReportResource extends BaseResource
{
    protected static ?string $model = ActivityReportModel::class;

    protected static ?string $recordTitleAttribute = 'fiscal_year';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-chart-bar';

    protected static ?int $navigationSort = 40;

    protected static ?string $slug = 'memorias-de-actividades';

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Association->getLabel();
    }

    public static function getNavigationLabel(): string
    {
        return ReportTexts::text('navigation');
    }

    public static function getModelLabel(): string
    {
        return ReportTexts::text('model.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return ReportTexts::text('model.plural');
    }

    /**
     * The heading of the list and the breadcrumbs; the plural label goes inside sentences
     */
    public static function getTitleCasePluralModelLabel(): string
    {
        return self::getNavigationLabel();
    }

    /**
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return $record instanceof ActivityReportModel ? [
            ReportTexts::text('fields.period') => self::period($record),
            ReportTexts::text('fields.status') => ReportTexts::status($record->status),
        ] : [];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->schema([
                    ReportFields::startsOn(),
                    ReportFields::endsOn(),
                    ReportFields::suggestedFiscalYear(),
                    ReportFields::fiscalYear(),
                ])
                ->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('fiscal_year')
                    ->label(ReportTexts::text('fields.fiscal_year'))
                    ->searchable()
                    ->sortable()
                    ->wrap(),

                TextColumn::make('period')
                    ->label(ReportTexts::text('fields.period'))
                    ->state(self::period(...))
                    ->sortable(['starts_on'])
                    ->visibleFrom('sm'),

                TextColumn::make('status')
                    ->label(ReportTexts::text('fields.status'))
                    ->badge()
                    ->formatStateUsing(static fn (ReportStatus $state): string => ReportTexts::status($state))
                    ->color(static fn (ReportStatus $state): string => ReportTexts::statusColor($state)),

                TextColumn::make('generated_at')
                    ->label(ReportTexts::text('fields.generated_at'))
                    ->dateTime('d/m/Y H:i')
                    ->placeholder(ReportTexts::text('never_generated'))
                    ->sortable()
                    ->visibleFrom('xl'),
            ])
            ->recordActions([
                ActionGroup::make([
                    self::detailsAction(),
                    EditAction::make(),
                    self::deleteAction(),
                ]),
            ])
            ->defaultSort('starts_on', 'desc');
    }

    /**
     * «Ver detalles» hides itself from the width where every column shows, except while it is all
     * the report offers: the menu would open empty
     */
    private static function detailsAction(): Action
    {
        return RowDetailsAction::make()
            ->extraAttributes(static function (Action $action, ActivityReportModel $record): array {
                $table = $action->getTable();
                $offersMore = $record->status->isEditable() || $record->status->isDeletable();

                return $table instanceof Table && $offersMore ? array_filter(['class' => RowDetailsAction::hiddenFromClass($table)]) : [];
            });
    }

    /**
     * Deleting cannot be undone: a dialog with a box to tick, a closed report too. The service
     * checks the status again, so a report that started to be generated meanwhile stays.
     */
    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription(ReportTexts::text('delete.description'))
            ->schema([
                Checkbox::make('confirmation')
                    ->label(ReportTexts::text('delete.confirmation'))
                    ->accepted()
                    ->required()
                    ->validationMessages([
                        'accepted' => ReportTexts::text('delete.confirmation_missing'),
                        'required' => ReportTexts::text('delete.confirmation_missing'),
                    ]),
            ])
            ->using(static function (ActivityReportModel $record): bool {
                try {
                    app(ActivityReportServiceInterface::class)->delete($record->id);
                } catch (ReportLockedException) {
                    return false;
                } catch (ActivityReportNotFoundException) {
                    // Somebody else deleted it first: it is gone, as asked
                    return true;
                }

                return true;
            })
            ->failureNotificationTitle(ReportTexts::text('delete.refused'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListActivityReports::route('/'),
            'create' => CreateActivityReport::route('/create'),
            'edit' => EditActivityReport::route('/{record}/edit'),
        ];
    }

    private static function period(ActivityReportModel $record): string
    {
        return ReportTexts::period(ReportPeriod::between($record->starts_on, $record->ends_on));
    }
}
