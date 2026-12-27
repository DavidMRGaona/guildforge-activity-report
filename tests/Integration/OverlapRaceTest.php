<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use Closure;
use Modules\ActivityReport\Application\DTOs\ActivityReportDataDTO;
use Modules\ActivityReport\Application\Services\ReportSettingsServiceInterface;
use Modules\ActivityReport\Domain\Exceptions\PeriodOverlapsException;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Domain\Repositories\TextsRepositoryInterface;
use Modules\ActivityReport\Domain\Settings\ReportSettings;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories\EloquentActivityReportRepository;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories\EloquentTextsRepository;
use Modules\ActivityReport\Infrastructure\Services\ActivityReportService;
use Modules\ActivityReport\Tests\Support\RacesOnTwoConnections;
use Tests\TestCase;

/**
 * Two people giving two reports the same days at once, adding or moving them. The second waits for
 * the first and then finds its report.
 */
final class OverlapRaceTest extends TestCase
{
    use RacesOnTwoConnections;

    protected function setUp(): void
    {
        parent::setUp();

        // The module is not enabled here, so neither are its bindings
        $this->app->bind(ActivityReportRepositoryInterface::class, EloquentActivityReportRepository::class);
        $this->app->bind(TextsRepositoryInterface::class, EloquentTextsRepository::class);
        // Nor are the settings of the core in the schema of the race
        $settings = $this->createStub(ReportSettingsServiceInterface::class);
        $settings->method('current')->willReturn(new ReportSettings);
        $this->app->instance(ReportSettingsServiceInterface::class, $settings);
        $this->setUpRace();
    }

    protected function tearDown(): void
    {
        $this->tearDownRace();

        parent::tearDown();
    }

    public function test_the_first_two_reports_ever_do_not_overlap_when_added_at_once(): void
    {
        $this->race(fn () => $this->add('Primera', 2026), fn () => $this->add('Segunda', 2026), 'Primera');

        $this->assertSame(['Primera' => 2026], $this->stored());
    }

    public function test_two_reports_added_at_once_do_not_overlap_once_there_are_others(): void
    {
        $this->add('Anterior', 2025);

        $this->race(fn () => $this->add('Primera', 2026), fn () => $this->add('Segunda', 2026), 'Primera');

        $this->assertSame(['Anterior' => 2025, 'Primera' => 2026], $this->stored());
    }

    public function test_a_report_moved_and_another_added_at_once_do_not_overlap(): void
    {
        $moved = $this->add('Movida', 2025);

        $this->race(fn () => $this->move($moved, 'Movida', 2026), fn () => $this->add('Nueva', 2026), 'Movida');

        $this->assertSame(['Movida' => 2026], $this->stored());
    }

    public function test_a_report_added_and_another_moved_at_once_do_not_overlap(): void
    {
        $moved = $this->add('Movida', 2025);

        $this->race(fn () => $this->add('Nueva', 2026), fn () => $this->move($moved, 'Movida', 2026), 'Nueva');

        $this->assertSame(['Movida' => 2025, 'Nueva' => 2026], $this->stored());
    }

    public function test_two_reports_moved_at_once_do_not_overlap(): void
    {
        $first = $this->add('Primera', 2024);
        $second = $this->add('Segunda', 2025);

        $this->race(fn () => $this->move($first, 'Primera', 2026), fn () => $this->move($second, 'Segunda', 2026), 'Primera');

        $this->assertSame(['Segunda' => 2025, 'Primera' => 2026], $this->stored());
    }

    /**
     * Once the first is committed, the second is refused because of it
     *
     * @param  Closure(): mixed  $first
     * @param  Closure(): mixed  $second
     */
    private function race(Closure $first, Closure $second, string $winner): void
    {
        // The first time ever it waits to create the row of the lock, and afterwards to hold it
        $this->secondWaitsForFirst($first, $second, '/^(insert into "activity_report_locks" .* on conflict do nothing|select .* from "activity_report_locks" .* for update)$/');

        try {
            $second();
            $this->fail('The second write should be refused');
        } catch (PeriodOverlapsException $refused) {
            $this->assertSame($winner, $refused->other->fiscalYear->value);
        }
    }

    private function add(string $fiscalYear, int $year): string
    {
        return $this->service()->create($this->yearOf($fiscalYear, $year))->id;
    }

    private function move(string $id, string $fiscalYear, int $year): void
    {
        $this->service()->update($id, $this->yearOf($fiscalYear, $year));
    }

    private function yearOf(string $fiscalYear, int $year): ActivityReportDataDTO
    {
        return new ActivityReportDataDTO($fiscalYear, $year.'-01-01', $year.'-12-31');
    }

    private function service(): ActivityReportService
    {
        return $this->app->make(ActivityReportService::class);
    }

    /**
     * @return array<string, int> first year of each report by its fiscal year, in order
     */
    private function stored(): array
    {
        $years = [];

        foreach (ActivityReportModel::query()->orderBy('starts_on')->get() as $report) {
            $years[$report->fiscal_year] = $report->starts_on->year;
        }

        return $years;
    }
}
