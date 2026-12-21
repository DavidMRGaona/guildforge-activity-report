<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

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
 * Two people adding a report for the same days at once, on two real connections (PostgreSQL only:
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
        $this->race();

        $this->assertSame(['Primera'], ActivityReportModel::query()->pluck('fiscal_year')->all());
    }

    public function test_two_reports_added_at_once_do_not_overlap_once_there_are_others(): void
    {
        $this->add('Anterior', 2025);

        $this->race();

        $this->assertSame(['Anterior', 'Primera'], ActivityReportModel::query()->orderBy('starts_on')->pluck('fiscal_year')->all());
    }

    private function race(): void
    {
        DB::connection(self::FIRST)->beginTransaction();
        $this->add('Primera', 2026);

        DB::setDefaultConnection(self::SECOND);
        DB::statement("SET lock_timeout = '300ms'");

        try {
            $this->add('Segunda', 2026);
            $this->fail('The second report was added without waiting for the first');
        } catch (QueryException $waited) {
            $this->assertSame('55P03', (string) $waited->getCode(), 'Expected a lock timeout');
        }

        DB::connection(self::FIRST)->commit();

        try {
            $this->add('Segunda', 2026);
            $this->fail('The second report should be refused');
        } catch (PeriodOverlapsException $refused) {
            $this->assertSame('Primera', $refused->other->fiscalYear->value);
        }
    }

    private function add(string $fiscalYear, int $year): void
    {
        $this->app->make(ActivityReportService::class)
            ->create(new ActivityReportDataDTO($fiscalYear, $year.'-01-01', $year.'-12-31'));
    }
}
