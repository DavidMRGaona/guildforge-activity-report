<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Support;

use Closure;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Two people writing at once, on two real connections (PostgreSQL only: SQLite writes one transaction
 * at a time). The module's tables live in a schema of their own, committed and dropped at the end, so
 * nothing is left for the other tests: these neither enable the module nor touch the shared tables.
 */
trait RacesOnTwoConnections
{
    private const string FIRST = 'activity_report_race_first';

    private const string SECOND = 'activity_report_race_second';

    private string $default = '';

    private string $schema = '';

    protected function setUpRace(): void
    {
        $this->default = (string) config('database.default');

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Row locks need PostgreSQL');
        }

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

    protected function tearDownRace(): void
    {
        if ($this->schema !== '') {
            DB::setDefaultConnection($this->default);
            DB::purge(self::SECOND);
            DB::connection(self::FIRST)->statement('DROP SCHEMA '.$this->schema.' CASCADE');
            DB::purge(self::FIRST);
        }
    }

    /**
     * The first write stays uncommitted while the second is tried on the other connection, where it
     * must wait: it gives up after a short timeout, which proves it. It has to wait at the query that
     * takes the lock (`$at`), before it reads anything it decides on: one that waits later, when it
     * writes, has already decided on what it read before the first ended. Then the first is committed,
     * and the second is what the test does next.
     *
     * @param  Closure(): mixed  $first
     * @param  Closure(): mixed  $second
     * @param  string  $at  a pattern of the SQL it waits at
     * @param  class-string<Throwable>  $refused  what the second throws when it gives up waiting
     */
    private function secondWaitsForFirst(Closure $first, Closure $second, string $at, string $refused = QueryException::class): void
    {
        DB::connection(self::FIRST)->beginTransaction();
        $first();

        DB::setDefaultConnection(self::SECOND);
        DB::statement("SET lock_timeout = '300ms'");
        $last = '';
        DB::connection(self::SECOND)->beforeExecuting(static function (string $query) use (&$last): void {
            $last = $query;
        });
        $waited = null;

        try {
            $second();
        } catch (Throwable $exception) {
            $waited = $exception;
        }

        $this->assertInstanceOf($refused, $waited, 'The second write did not wait for the first');
        $this->assertMatchesRegularExpression($at, $last, 'It waited, but not at the lock');

        if ($waited instanceof QueryException) {
            $this->assertSame('55P03', (string) $waited->getCode(), 'Expected a lock timeout');
        }

        DB::connection(self::FIRST)->commit();
    }
}
