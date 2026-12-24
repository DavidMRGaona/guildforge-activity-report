<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Feature\Filament;

use Filament\GlobalSearch\GlobalSearchResult;
use Modules\ActivityReport\Application\Authorization\ActivityReportPermissions;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Filament\Resources\ActivityReportResource;
use Modules\ActivityReport\Tests\Support\ActsWithReportPermissions;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Tests\Support\Filament\AdminPanel;
use Tests\Support\Filament\AssertsGlobalSearchConvention;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The panel search (Cmd/Ctrl+K) finds a report by its fiscal year
 */
final class PanelSearchTest extends ModuleTestCase
{
    use ActsWithReportPermissions;
    use AssertsGlobalSearchConvention;
    use CreatesActivityReports;

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([ActivityReportResource::class]);
        $this->actingAs($this->userWith(ActivityReportPermissions::MANAGE));
    }

    public function test_the_resource_says_how_the_search_finds_it(): void
    {
        $this->assertSame(['fiscal_year'], ActivityReportResource::getGloballySearchableAttributes());
        $this->assertPanelResourcesDeclareGlobalSearch('Modules\\ActivityReport\\');
    }

    public function test_a_draft_leads_to_its_page_and_tells_its_period_and_status(): void
    {
        $report = $this->report('Curso 2026', '2026-01-01', '2026-12-31');
        $this->report('2025');

        $results = $this->search('curso');

        $this->assertCount(1, $results);
        $this->assertSame('Curso 2026', $results[0]->title);
        $this->assertSame(['Periodo' => '01/01/2026 – 31/12/2026', 'Estado' => 'Borrador'], $results[0]->details);
        $this->assertSame(ActivityReportResource::getUrl('view', ['record' => $report]), $results[0]->url);
    }

    public function test_a_closed_report_leads_to_its_page_too(): void
    {
        $report = $this->report('2025', status: ReportStatus::Closed);

        $results = $this->search('2025');

        $this->assertCount(1, $results);
        $this->assertSame(ActivityReportResource::getUrl('view', ['record' => $report]), $results[0]->url);
    }

    public function test_nobody_without_the_permission_finds_a_report(): void
    {
        $this->report('2026');
        $this->actingAs($this->userWith());

        $this->assertSame([], $this->search('2026'));
    }

    /**
     * @return list<GlobalSearchResult>
     */
    private function search(string $query): array
    {
        $results = AdminPanel::get()->getGlobalSearchProvider()?->getResults($query);
        $this->assertNotNull($results);
        $found = [];

        foreach ($results->getCategories()['Memorias de actividades'] ?? [] as $result) {
            $this->assertInstanceOf(GlobalSearchResult::class, $result);
            $found[] = $result;
        }

        return $found;
    }
}
