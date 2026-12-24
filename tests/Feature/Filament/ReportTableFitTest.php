<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature\Filament;

use App\Filament\Actions\RowDetailsAction;
use Filament\Actions\ActionGroup;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Livewire\Livewire;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ListActivityReports;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The table fits the panel at 375, 768, 1024 and 1280 px with the sidebar open: row actions in one
 * ⋯ menu headed by «Ver detalles», the fiscal year wraps and the secondary columns show only from
 * the width where they fit.
 */
final class ReportTableFitTest extends ModuleTestCase
{
    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([ActivityReportResource::class]);
        $this->actingAsPanelAdmin();
    }

    public function test_row_actions_sit_in_a_single_menu_headed_by_the_details(): void
    {
        $actions = $this->table()->getRecordActions();

        $this->assertCount(1, $actions);
        $group = array_first($actions);
        $this->assertInstanceOf(ActionGroup::class, $group);
        $this->assertSame([RowDetailsAction::NAME, 'view', 'edit', 'delete'], array_keys($group->getFlatActions()));
    }

    public function test_secondary_columns_show_from_the_width_where_they_fit(): void
    {
        $columns = ['fiscal_year' => null, 'period' => 'sm', 'status' => null, 'generated_at' => 'xl'];
        $table = $this->table();

        $this->assertSame(array_keys($columns), array_keys($table->getColumns()));

        foreach ($columns as $name => $breakpoint) {
            $column = $table->getColumn($name);
            $this->assertInstanceOf(Column::class, $column);
            $this->assertSame($breakpoint, $column->getVisibleFrom(), $name);
        }

        $fiscalYear = $table->getColumn('fiscal_year');
        $this->assertInstanceOf(TextColumn::class, $fiscalYear);
        $this->assertTrue($fiscalYear->canWrap());
    }

    private function table(): Table
    {
        $page = Livewire::test(ListActivityReports::class)->instance();
        $this->assertInstanceOf(ListActivityReports::class, $page);

        return $page->getTable();
    }
}
