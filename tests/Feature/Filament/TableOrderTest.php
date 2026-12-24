<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature\Filament;

use App\Application\PeriodActivities\DTOs\ActivityCampaignDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use Filament\Tables\Columns\Column;
use Filament\Tables\Contracts\HasTable;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ListActivityReports;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages\ViewActivityReport;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource\RelationManagers\ActivitiesRelationManager;
use Modules\ActivityReport\Filament\Support\ActivitySection;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportActivityModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\ActsWithReportPermissions;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The order of the tables: the same on every page, whatever they are sorted by, with what is not known
 * at the end in both databases
 */
final class TableOrderTest extends ModuleTestCase
{
    use ActsWithReportPermissions;
    use CreatesActivityReports;
    use GeneratesReports;

    private const string EVENT = '019b0000-0000-7000-8000-0000000000e1';

    private const string LATER = '019b0000-0000-7000-8000-0000000000a1';

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo($this->at('2026-06-15 10:00'));
        $this->registerOnAdminPanel([ActivityReportResource::class]);
        $this->fakeWeb();
        $this->actingAs($this->userWith(ActivityReportPermissions::MANAGE));
    }

    public function test_every_order_of_the_activities_ends_with_the_key_in_every_section(): void
    {
        $report = $this->reportWithEverySection();

        foreach (ActivitySection::cases() as $section) {
            $page = $this->activities($report)->set('activeTab', $section->value);
            $this->assertSame($section->value, $page->get('activeTab'));
            $this->assertEveryOrderEndsWithTheKey($page, ['starts_at', 'attendees', 'attendees_members', 'attendees_non_members', 'attendees_no_data', 'volunteers']);
        }
    }

    public function test_every_order_of_the_reports_ends_with_the_key(): void
    {
        $this->report('2026');

        $this->assertEveryOrderEndsWithTheKey(Livewire::test(ListActivityReports::class), ['fiscal_year', 'period', 'generated_at']);
    }

    /**
     * All of them the same day at the same time and with nobody
     */
    public function test_no_activity_is_missing_nor_repeated_from_one_page_to_the_next(): void
    {
        $this->web->read('game-tables.table', 'Partidas', array_map(fn (int $game): PeriodActivityDTO => $this->webGame("g{$game}"), range(1, 23)));
        $page = $this->activities($this->generate($this->report('2026')))->set('activeTab', 'games')->set('tableRecordsPerPage', 5);

        foreach ([null, 'attendees:desc'] as $sort) {
            $page->set('tableSort', $sort);
            $seen = [];
            foreach (range(1, 5) as $number) {
                $page->call('gotoPage', $number, $page->instance()->getTablePaginationPageName());
                $seen = [...$seen, ...array_column($this->records($page), 'source_id')];
            }

            $this->assertCount(23, $seen);
            $this->assertCount(23, array_unique($seen));
        }
    }

    public function test_what_is_not_known_goes_last_in_both_directions(): void
    {
        $few = '019b0000-0000-7000-8000-0000000000e2';
        $this->web->read('core.event', 'Eventos', [
            $this->webEvent(self::EVENT, 'Sin datos'),
            $this->webEvent(self::LATER, 'Muchos', [$this->account(), $this->account()]),
            $this->webEvent($few, 'Pocos', [$this->account()]),
        ]);
        $page = $this->activities($this->generate($this->report('2026')));

        $page->set('tableSort', 'attendees:desc');
        $this->assertSame(['Muchos', 'Pocos', 'Sin datos'], $this->titles($page));
        $page->set('tableSort', 'attendees:asc');
        $this->assertSame(['Pocos', 'Muchos', 'Sin datos'], $this->titles($page));
    }

    public function test_what_an_event_holds_is_grouped_by_the_day_of_the_event(): void
    {
        // The one of May has the lower id, and its row is made first
        $this->web->read('core.event', 'Eventos', [
            $this->webEvent(self::LATER, 'Mayo', [$this->account()], at: '2026-05-10 10:00'),
            $this->webEvent(self::EVENT, 'Marzo', [$this->account()]),
        ]);
        $this->web->read('game-tables.table', 'Partidas', [
            $this->webGame('may-1', 'Mayo 1', eventId: self::LATER, at: '2026-05-10 11:00'),
            $this->webGame('march-1', 'Marzo 1', eventId: self::EVENT),
            $this->webGame('may-2', 'Mayo 2', eventId: self::LATER, at: '2026-05-10 12:00'),
            $this->webGame('march-2', 'Marzo 2', eventId: self::EVENT, at: '2026-03-14 12:00'),
        ]);

        $page = $this->activities($this->generate($this->report('2026')))->set('activeTab', 'within');

        $this->assertSame(['Marzo 1', 'Marzo 2', 'Mayo 1', 'Mayo 2'], $this->titles($page));
        $page->assertSeeInOrder(['Marzo 1', 'Mayo 1']);
    }

    /**
     * Filament shows everything mixed when the section it had open is no longer there
     */
    public function test_a_section_that_is_gone_after_generating_again_goes_back_to_the_first(): void
    {
        $report = $this->reportWithEverySection();

        foreach (['apart', 'within'] as $section) {
            $page = $this->activities($report)->set('activeTab', $section);
            $this->assertCount(1, $this->records($page));
        }

        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('loose', 'Suelta'), $this->webGame('goes', 'Vuelve')]);
        $report->activities()->where('source_id', 'inside')->delete();
        $this->generate($report);
        $page->call('$refresh');

        $this->assertSame('events', $page->get('activeTab'));
        $this->assertSame(['Jornadas'], $this->titles($page));

        $page->set('activeTab', 'nothing-like-this');
        $this->assertSame(['events', ['Jornadas']], [$page->get('activeTab'), $this->titles($page)]);
    }

    /**
     * @param  Testable<covariant HasTable&Component>  $page
     * @param  list<string>  $sortable
     */
    private function assertEveryOrderEndsWithTheKey(Testable $page, array $sortable): void
    {
        $columns = array_filter($page->instance()->getTable()->getColumns(), static fn (Column $column): bool => $column->isSortable());
        $this->assertSame($sortable, array_keys($columns));

        foreach ([null, ...array_map(static fn (string $column): string => $column.':asc', $sortable), ...array_map(static fn (string $column): string => $column.':desc', $sortable)] as $sort) {
            $sql = $page->set('tableSort', $sort)->instance()->getFilteredSortedTableQuery()?->toSql();

            $this->assertMatchesRegularExpression('/ order by .+, "activity_report_(activities|reports)"\."id" (asc|desc)$/', (string) $sql, (string) $sort);
        }
    }

    private function reportWithEverySection(): ActivityReportModel
    {
        $this->web->read('core.event', 'Eventos', [$this->webEvent(self::EVENT, accounts: [$this->account()])]);
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('inside', eventId: self::EVENT), $this->webGame('loose', 'Suelta'), $this->webGame('goes')]);
        $this->web->read('game-tables.campaign_session', 'Sesiones', [$this->webSession('s1', 'Uno', [], new ActivityCampaignDTO('c1', 'La Marca del Este'))]);
        $report = $this->generate($this->report('2026'));
        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('inside', eventId: self::EVENT), $this->webGame('loose', 'Suelta')]);

        return $this->generate($report);
    }

    /**
     * The ones of the page shown, in order
     *
     * @param  Testable<ActivitiesRelationManager>  $page
     * @return list<ActivityReportActivityModel>
     */
    private function records(Testable $page): array
    {
        $shown = $page->instance()->getTableRecords();
        $this->assertIsIterable($shown);
        $records = [];
        foreach ($shown as $record) {
            $this->assertInstanceOf(ActivityReportActivityModel::class, $record);
            $records[] = $record;
        }

        return $records;
    }

    /**
     * @param  Testable<ActivitiesRelationManager>  $page
     * @return list<string>
     */
    private function titles(Testable $page): array
    {
        return array_column($this->records($page), 'title');
    }

    /**
     * @return Testable<ActivitiesRelationManager>
     */
    private function activities(ActivityReportModel $report): Testable
    {
        return Livewire::test(ActivitiesRelationManager::class, ['ownerRecord' => $report, 'pageClass' => ViewActivityReport::class]);
    }
}
