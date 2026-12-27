<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;
use App\Application\PeriodTotals\DTOs\PeriodTotalsResultDTO;
use App\Application\PeriodTotals\Services\PeriodTotalsInterface;
use App\Application\PeriodTotals\Services\PeriodTotalsSourceRegistryInterface;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\ActivityReport\Application\Services\EditionContentsServiceInterface;
use Modules\ActivityReport\Domain\Draft\InternalLife;
use Modules\ActivityReport\Domain\Draft\InternalSource;
use Modules\ActivityReport\Domain\Draft\InternalTotal;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Review\Edition;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\PeriodTotals\FakePeriodTotalsSource;

/**
 * How much there was of what the modules count, as a generation asks for it and keeps it
 */
final class InternalLifeTest extends ModuleTestCase
{
    use CreatesActivityReports;
    use GeneratesReports;

    private const string MIGRATION = '/../../database/migrations/2026_12_27_000001_add_internal_life_to_activity_report_drafts_table.php';

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo($this->at('2026-06-15 10:00'));
        $this->fakeWeb();
    }

    public function test_the_totals_of_each_source_are_kept_with_their_names(): void
    {
        $this->periodTotals->read('surveys.survey', 'Encuestas', [new PeriodTotalDTO('answered', 'Encuestas con respuestas', 0)]);
        $this->periodTotals->read('forum.activity', 'Foro', [new PeriodTotalDTO('posts', 'Mensajes', 412), new PeriodTotalDTO('discussions', 'Conversaciones nuevas', 31)]);

        $life = $this->lifeOf($this->generate($this->report('2026')));

        // By type, and each total where its source puts it
        $this->assertSame(['forum.activity', 'surveys.survey'], array_column($life->sources, 'type'));
        $this->assertSame([['Foro', true, ['posts Mensajes 412', 'discussions Conversaciones nuevas 31']], ['Encuestas', true, ['answered Encuestas con respuestas 0']]], $this->told($life));
        $this->assertEquals($this->at('2026-06-15 10:00'), $life->sources[0]->readAt);
        $this->assertSame([[], false], [$life->unavailableModules, $life->modulesUnreadable]);
    }

    public function test_it_is_asked_for_the_same_period_as_the_activities(): void
    {
        $this->generate($this->report('2026'));

        $this->assertEquals($this->web->asked, $this->periodTotals->asked);
        $this->assertCount(1, $this->periodTotals->asked);
        $this->assertEquals([$this->at('2026-01-01 00:00'), $this->at('2027-01-01 00:00')], [$this->periodTotals->asked[0]->start, $this->periodTotals->asked[0]->end]);
    }

    /**
     * On PostgreSQL a source that fails would take the others and the generation with it
     */
    public function test_it_is_asked_outside_any_transaction(): void
    {
        $outside = DB::transactionLevel();
        $levels = [];
        $this->app->instance(PeriodTotalsInterface::class, new readonly class(static function () use (&$levels): void {
            $levels[] = DB::transactionLevel();
        }) implements PeriodTotalsInterface
        {

            public function __construct(private Closure $happens) {}

            public function totals(ActivityPeriod $period): PeriodTotalsResultDTO
            {
                ($this->happens)();

                return new PeriodTotalsResultDTO([]);
            }
        });

        $this->generate($this->report('2026'));

        $this->assertSame([$outside], $levels);
    }

    public function test_a_source_that_fails_keeps_what_it_gave_for_the_same_period(): void
    {
        $this->periodTotals->read('forum.activity', 'Foro', [new PeriodTotalDTO('posts', 'Mensajes', 412)])
            ->read('surveys.survey', 'Encuestas', [new PeriodTotalDTO('answers', 'Respuestas', 9)]);
        $report = $this->generate($this->report('2026'));

        // Twice in a row, and the second time it cannot even say its name
        foreach (['Foro', 'forum.activity'] as $label) {
            $this->travel(1)->months();
            $this->periodTotals->failed('forum.activity', $label)->read('surveys.survey', 'Encuestas', [new PeriodTotalDTO('answers', 'Respuestas', 12)]);
            $report = $this->generate($report);

            $life = $this->lifeOf($report);
            $this->assertSame([['Foro', false, ['posts Mensajes 412']], ['Encuestas', true, ['answers Respuestas 12']]], $this->told($life));
            $this->assertEquals($this->at('2026-06-15 10:00'), $life->sources[0]->readAt);
            $this->assertSame([ReportStatus::Draft, null], [$report->status, $report->generation_problem]);
        }
    }

    public function test_the_totals_of_another_period_are_never_kept(): void
    {
        $this->periodTotals->read('forum.activity', 'Foro', [new PeriodTotalDTO('posts', 'Mensajes', 412)]);
        $report = $this->generate($this->report('2026'));

        $this->periodTotals->failed('forum.activity', 'forum.activity');
        $report->forceFill(['ends_on' => '2026-09-30'])->save();
        $life = $this->lifeOf($this->generate($report));

        // Its name is still the one it had
        $this->assertSame([['Foro', false, null]], $this->told($life));
        $this->assertNull($life->sources[0]->readAt);
    }

    public function test_a_source_that_was_never_read_has_no_totals_and_no_zero(): void
    {
        $this->periodTotals->failed('forum.activity', 'Foro');

        $this->assertSame([['Foro', false, null]], $this->told($this->lifeOf($this->generate($this->report('2026')))));
    }

    public function test_a_source_nobody_offers_any_more_is_withdrawn(): void
    {
        foreach (['inactive', 'uninstalled'] as $how) {
            $this->fakeWeb();
            $this->periodTotals->read('forum.activity', 'Foro', [new PeriodTotalDTO('posts', 'Mensajes', 412)]);
            $report = $this->generate($this->report('2026'));

            $this->fakeWeb();
            $this->periodTotals->{$how}('Foro');
            $report = $this->generate($report);

            $this->assertSame([], $this->lifeOf($report)->sources, $how);
            $report->delete();
        }
    }

    /**
     * It may be the one that cannot be asked
     */
    public function test_a_source_whose_module_cannot_be_asked_keeps_its_totals(): void
    {
        foreach ([['unavailable', ['un-modulo-caido'], ['un-modulo-caido'], false], ['modulesUnreadable', [], [], true]] as [$how, $with, $unavailable, $unreadable]) {
            $this->fakeWeb();
            $this->periodTotals->read('un-modulo-caido.activity', 'Foro', [new PeriodTotalDTO('posts', 'Mensajes', 412)]);
            $report = $this->generate($this->report('2026'));

            $this->fakeWeb();
            $this->periodTotals->{$how}(...$with);
            $report = $this->generate($report);

            $life = $this->lifeOf($report);
            $this->assertSame([['Foro', false, ['posts Mensajes 412']]], $this->told($life), $how);
            $this->assertSame([$unavailable, $unreadable], [$life->unavailableModules, $life->modulesUnreadable]);
            // The external edition would say that some activity may be missing
            $this->assertSame([[], false], [$report->draft?->unavailable_modules, $report->draft?->modules_unreadable]);
            $report->delete();
        }
    }

    public function test_one_that_is_kept_stays_in_its_place(): void
    {
        $posts = [new PeriodTotalDTO('posts', 'Mensajes', 412)];
        $this->periodTotals->read('forum.activity', 'Foro', $posts)->read('surveys.survey', 'Encuestas', $posts);
        $report = $this->generate($this->report('2026'));

        $this->fakeWeb();
        $this->periodTotals->unavailable('forum')->read('surveys.survey', 'Encuestas', $posts);

        $this->assertSame(['forum.activity', 'surveys.survey'], array_column($this->lifeOf($this->generate($report))->sources, 'type'));
    }

    public function test_the_modules_that_do_not_run_are_kept_once(): void
    {
        $this->web->inactive('un-modulo-apagado')->uninstalled('Reservas');
        $this->periodTotals->inactive('un-modulo-apagado')->inactive('otro-modulo-apagado')->uninstalled('Reservas')->uninstalled('Encuestas')->unavailable('activity-report');

        $report = $this->generate($this->report('2026'));

        $this->assertSame([['un-modulo-apagado', 'otro-modulo-apagado'], ['Reservas', 'Encuestas']], [$report->draft?->inactive_modules, $report->draft?->uninstalled_modules]);
        // By the name people read
        $this->assertSame(['Memoria de actividades'], $this->lifeOf($report)->unavailableModules);
    }

    public function test_with_the_reader_of_the_core_a_source_that_breaks_costs_nothing_else(): void
    {
        $this->app->forgetInstance(PeriodTotalsInterface::class);
        $registry = $this->app->make(PeriodTotalsSourceRegistryInterface::class);
        $offer = function (string $id, FakePeriodTotalsSource $source) use ($registry): void {
            $this->app->instance('activity-report-tests.'.$id, $source);
            $registry->register('activity-report-tests.'.$id, 'activity-report');
        };
        $offer('good', new FakePeriodTotalsSource('activity-report.good', [new PeriodTotalDTO('things', 'Cosas', 3)], label: 'Bien'));
        $offer('bad', new FakePeriodTotalsSource('activity-report.bad', failure: new RuntimeException('somebody'), label: 'Mal'));

        $report = $this->generate($this->report('2026'));

        $this->assertSame(ReportStatus::Draft, $report->status);
        $this->assertSame([['Mal', false, null], ['Bien', true, ['things Cosas 3']]], $this->told($this->lifeOf($report)));
    }

    /**
     * What a report generated before does not have is not known: nothing was asked
     */
    public function test_the_migration_leaves_the_reports_there_are_without_any(): void
    {
        $this->periodTotals->read('forum.activity', 'Foro', [new PeriodTotalDTO('posts', 'Mensajes', 412)]);
        $report = $this->generate($this->report('2026'));
        $people = $report->draft?->getAttributes();

        $migration = require __DIR__.self::MIGRATION;
        $migration->down();
        $this->assertFalse(Schema::hasColumn('activity_report_drafts', 'internal_life'));
        $migration->up();

        $report->refresh();
        $this->assertNull($report->draft?->internalLife());
        $this->assertEquals([...$people ?? [], 'internal_life' => null], $report->draft?->getAttributes());
        $this->assertNull($this->app->make(EditionContentsServiceInterface::class)->of($report->id, Edition::Members)->internalLife);
        $this->assertCount(1, $this->lifeOf($this->generate($report))->sources);
    }

    private function lifeOf(ActivityReportModel $report): InternalLife
    {
        $life = $report->draft?->internalLife();
        $this->assertInstanceOf(InternalLife::class, $life);

        return $life;
    }

    /**
     * @return list<array{string, bool, list<string>|null}>
     */
    private function told(InternalLife $life): array
    {
        return array_map(static fn (InternalSource $source): array => [
            $source->label,
            $source->isRead,
            $source->totals === null ? null : array_map(static fn (InternalTotal $total): string => "{$total->key} {$total->label} {$total->count}", $source->totals),
        ], $life->sources);
    }
}
