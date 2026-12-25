<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Integration;

use Illuminate\Support\Facades\Schema;
use Tests\Support\Modules\ModuleTestCase;

final class ReportTableTest extends ModuleTestCase
{
    protected ?string $moduleName = 'activity-report';

    protected bool $autoEnableModule = true;

    /**
     * No account, not even who created it: this module keeps no personal data
     */
    public function test_a_report_keeps_nothing_about_anybody(): void
    {
        $this->assertEqualsCanonicalizing(
            ['id', 'fiscal_year', 'starts_on', 'ends_on', 'status', 'generated_at', 'generation_id', 'generation_problem', 'generation_requested_at', 'generation_started_at', 'closed_at', 'created_at', 'updated_at'],
            Schema::getColumnListing('activity_report_reports'),
        );
    }
}
