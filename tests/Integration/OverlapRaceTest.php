<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use Closure;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Modules\ActivityReport\Application\DTOs\ActivityReportDataDTO;
use Modules\ActivityReport\Domain\Exceptions\PeriodOverlapsException;
use Modules\ActivityReport\Domain\Repositories\ActivityReportRepositoryInterface;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Repositories\EloquentActivityReportRepository;
use Modules\ActivityReport\Infrastructure\Services\ActivityReportService;
use Tests\TestCase;

/**
 * Two people giving two reports the same days at once, adding or moving them, on two real connections (PostgreSQL only:
 * SQLite writes one transaction at a time). The second waits for the first and then finds its
 * report. The tables live in a schema of their own, committed and dropped at the end, so nothing
 * is left for the other tests: this one neither enables the module nor touches the shared tables.
 */
final class OverlapRaceTest extends TestCase
{
    private const string FIRST = 'activity_report_race_first';

    private const string SECOND = 'activity_report_race_second';

    private string $default = '';

    private string $schema = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->default = (string) config('database.default');

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Row locks need PostgreSQL');
        }

        // The module is not enabled here, so neither are its bindings
        $this->app->bind(ActivityReportRepositoryInterface::class, EloquentActivityReportRepository::class);
        $this->schema = 'activity_report_race_'.bin2hex(random_bytes(6));

        foreach ([self::FIRST, self::SECOND] as $connection) {
            config(['database.connections.'.$connection => ['search_path' => $this->schema] + (array) config('database.connections.'.$this->default)]);
        }

        DB::connection(self::FIRST)->statement('CREATE SCHEMA '.$this->schema);
        DB::setDefaultConnection(self::FIRST);

        foreach (File::glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
            $migration = require $file;
            $this->assertInstanceOf(Migration::class, $migration);
            $this->assertTrue(method_exists($migration, 'up'));
            $migration->up();
        }
    }

    protected function tearDown(): void
    {
        if ($this->schema !== '') {
            DB::setDefaultConnection($this->default);
            DB::purge(self::SECOND);
            DB::connection(self::FIRST)->statement('DROP SCHEMA '.$this->schema.' CASCADE');
            DB::purge(self::FIRST);
        }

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
     * The first write stays uncommitted while the second is tried on the other connection: it must
     * wait (it gives up after a short timeout, which proves it) and, once the first is committed,
     * be refused because of it.
     *
     * @param  Closure(): mixed  $first
     * @param  Closure(): mixed  $second
     */
    private function race(Closure $first, Closure $second, string $winner): void
    {
        DB::connection(self::FIRST)->beginTransaction();
        $first();

        DB::setDefaultConnection(self::SECOND);
        DB::statement("SET lock_timeout = '300ms'");

        try {
            $second();
            $this->fail('The second write did not wait for the first');
        } catch (QueryException $waited) {
            $this->assertSame('55P03', (string) $waited->getCode(), 'Expected a lock timeout');
        }

        DB::connection(self::FIRST)->commit();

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
