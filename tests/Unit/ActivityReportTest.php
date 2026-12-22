<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit;

use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\ValueObjects\FiscalYear;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ActivityReportTest extends TestCase
{
    private const string ID = '0195f3a2-7c1e-7d4b-9a8e-000000000001';

    public function test_a_new_report_is_a_draft_never_generated(): void
    {
        $report = ActivityReport::draft(self::ID, FiscalYear::of('2026'), ReportPeriod::calendarYear(2026));

        $this->assertSame(ReportStatus::Draft, $report->status);
        $this->assertNull($report->generatedAt);
    }

    public function test_a_draft_changes_its_year_and_period(): void
    {
        $report = $this->report(ReportStatus::Draft);

        $report->change(FiscalYear::of('2026-2027'), ReportPeriod::fromDays('2026-09-01', '2027-08-31'));

        $this->assertSame('2026-2027', $report->fiscalYear->value);
        $this->assertSame('2026-09-01', $report->period->startsOn->format('Y-m-d'));
    }

    #[DataProvider('statuses')]
    public function test_only_a_draft_is_edited_and_one_being_generated_is_not_deleted(ReportStatus $status, bool $editable, bool $deletable): void
    {
        $this->assertSame($editable, $status->isEditable());
        $this->assertSame($deletable, $status->isDeletable());

        $this->assertSame($editable, $this->isAllowed(fn () => $this->report($status)->change(FiscalYear::of('Otro'), ReportPeriod::calendarYear(2030)), $status));
        $this->assertSame($deletable, $this->isAllowed(fn () => $this->report($status)->assertDeletable(), $status));
    }

    /**
     * @return array<string, array{ReportStatus, bool, bool}>
     */
    public static function statuses(): array
    {
        return [
            'draft' => [ReportStatus::Draft, true, true],
            'generating' => [ReportStatus::Generating, false, false],
            'closed' => [ReportStatus::Closed, false, true],
        ];
    }

    /**
     * @param  callable(): mixed  $change
     */
    private function isAllowed(callable $change, ReportStatus $status): bool
    {
        try {
            $change();
        } catch (ReportLockedException $refused) {
            $this->assertSame($status, $refused->status);

            return false;
        }

        return true;
    }

    private function report(ReportStatus $status): ActivityReport
    {
        return ActivityReport::restore(self::ID, FiscalYear::of('2026'), ReportPeriod::calendarYear(2026), $status, null);
    }
}
