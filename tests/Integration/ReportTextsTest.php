<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Modules\ActivityReport\Application\Services\ReportTextsServiceInterface;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Exceptions\TextsChangedException;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use Modules\ActivityReport\Domain\Texts\Signature;
use Modules\ActivityReport\Domain\Texts\TextSection;
use Modules\ActivityReport\Tests\Support\AssertsRefusals;
use Modules\ActivityReport\Tests\Support\CreatesActivityReports;
use Modules\ActivityReport\Tests\Support\GeneratesReports;
use Tests\Support\Modules\ModuleTestCase;

/**
 * What the board writes of its own, stored apart from what a generation writes
 */
final class ReportTextsTest extends ModuleTestCase
{
    use AssertsRefusals;
    use CreatesActivityReports;
    use GeneratesReports;

    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    public function test_a_report_without_texts_has_none(): void
    {
        $this->assertEquals(new BoardTexts, $this->texts()->of($this->report('2026')->id));
    }

    public function test_they_are_kept_as_written_and_in_order(): void
    {
        $report = $this->report('2026');
        $other = $this->report('2025');
        $written = $this->written();
        $this->texts()->save($report->id, 0, $written);

        $texts = $this->texts()->of($report->id);
        $this->assertEquals(new BoardTexts($written->introduction, $written->sections, $written->signature, 1), $texts);
        $this->assertSame('2027-01-15', $texts->signature->day?->format('Y-m-d'));
        $this->assertTrue($this->texts()->of($other->id)->isEmpty());

        // Written whole: the order is the one given, and what is not there any more goes
        $this->texts()->save($report->id, 1, new BoardTexts(sections: array_reverse($written->sections)));
        $texts = $this->texts()->of($report->id);
        $this->assertSame([null, ['Valoración', 'Bajas'], true, 2], [$texts->introduction, array_column($texts->sections, 'title'), $texts->signature->isEmpty(), $texts->revision]);
    }

    /**
     * On PostgreSQL a column too short for them would refuse the row
     */
    public function test_the_longest_texts_fit(): void
    {
        $long = static fn (int $length): string => str_repeat('€', $length);
        $longest = new BoardTexts(
            $long(BoardTexts::MAX_INTRODUCTION),
            array_fill(0, BoardTexts::MAX_SECTIONS, new TextSection($long(TextSection::MAX_TITLE), $long(TextSection::MAX_BODY))),
            new Signature(array_fill(0, Signature::MAX_ROLES, $long(Signature::MAX_ROLE)), $long(Signature::MAX_PLACE), new DateTimeImmutable('2027-01-15')),
        );
        $report = $this->report('2026');
        $this->texts()->save($report->id, 0, $longest);

        $this->assertEquals([$longest->introduction, $longest->sections, $longest->signature], [$this->texts()->of($report->id)->introduction, $this->texts()->of($report->id)->sections, $this->texts()->of($report->id)->signature]);
    }

    public function test_the_second_of_two_people_does_not_write_over_the_first(): void
    {
        $report = $this->report('2026');
        $this->texts()->save($report->id, 0, new BoardTexts('De la primera'));

        $this->assertRefused(TextsChangedException::class, fn () => $this->texts()->save($report->id, 0, new BoardTexts('De la segunda')));
        $this->assertSame('De la primera', $this->texts()->of($report->id)->introduction);
    }

    public function test_only_a_draft_is_written(): void
    {
        $report = $this->report('2026');
        $this->texts()->save($report->id, 0, $this->written());

        foreach ([ReportStatus::Generating, ReportStatus::Closed] as $status) {
            $report->forceFill(['status' => $status])->save();
            $this->assertRefused(ReportLockedException::class, fn () => $this->texts()->save($report->id, 1, new BoardTexts('Tarde')));
        }
        $this->assertSame(1, $this->texts()->of($report->id)->revision);
        $this->assertRefused(ActivityReportNotFoundException::class, fn () => $this->texts()->save('019b0000-0000-7000-8000-0000000000ff', 0, new BoardTexts('Nada')));
    }

    public function test_a_generation_does_not_touch_them_and_deleting_the_report_deletes_them(): void
    {
        $this->travelTo($this->at('2026-06-15 10:00'));
        $this->fakeWeb();
        $report = $this->report('2026');
        $this->texts()->save($report->id, 0, $this->written());
        $before = DB::table('activity_report_texts')->get()->toJson();

        $this->web->read('game-tables.table', 'Partidas', [$this->webGame('g')]);
        $this->generate($this->generate($report));
        $this->assertSame($before, DB::table('activity_report_texts')->get()->toJson());

        $report->delete();
        $this->assertSame(0, DB::table('activity_report_texts')->count());
    }

    private function written(): BoardTexts
    {
        return new BoardTexts(
            "Un año con <b>mucho</b> juego.\n\nY con gente nueva.",
            [new TextSection('Bajas', 'Sin bajas.', inExternal: false), new TextSection('Valoración', "Buena.\n\nMejorable.")],
            new Signature(['Presidencia', 'Secretaría'], 'Madrid', new DateTimeImmutable('2027-01-15')),
        );
    }

    private function texts(): ReportTextsServiceInterface
    {
        return $this->app->make(ReportTextsServiceInterface::class);
    }
}
