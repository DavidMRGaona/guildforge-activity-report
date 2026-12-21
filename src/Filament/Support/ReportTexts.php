<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\Enums\ReportStatus;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;

/**
 * How reports read in the panel
 */
final class ReportTexts
{
    /** «01/01/2026 – 31/12/2026» */
    public static function period(ReportPeriod $period): string
    {
        return $period->startsOn->format('d/m/Y').' – '.$period->endsOn->format('d/m/Y');
    }

    public static function status(ReportStatus $status): string
    {
        return self::text('statuses.'.$status->value);
    }

    public static function statusColor(ReportStatus $status): string
    {
        return match ($status) {
            ReportStatus::Draft => 'warning',
            ReportStatus::Generating => 'info',
            ReportStatus::Closed => 'success',
        };
    }

    public static function overlaps(ActivityReport $other): string
    {
        return self::text('validation.overlaps', [
            'year' => $other->fiscalYear->value,
            'period' => self::period($other->period),
        ]);
    }

    /**
     * @param  array<string, string>  $replace
     */
    public static function text(string $key, array $replace = []): string
    {
        return (string) __('activity-report::messages.reports.'.$key, $replace);
    }
}
