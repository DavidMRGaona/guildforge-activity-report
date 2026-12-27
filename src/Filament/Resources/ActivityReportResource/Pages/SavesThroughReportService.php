<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Resources\ActivityReportResource\Pages;

use Illuminate\Validation\ValidationException;
use Modules\ActivityReport\Application\DTOs\ActivityReportDataDTO;
use Modules\ActivityReport\Domain\Exceptions\ActivityReportNotFoundException;
use Modules\ActivityReport\Domain\Exceptions\InvalidFiscalYearException;
use Modules\ActivityReport\Domain\Exceptions\InvalidReportPeriodException;
use Modules\ActivityReport\Domain\Exceptions\PeriodOverlapsException;
use Modules\ActivityReport\Domain\Exceptions\ReportLockedException;
use Modules\ActivityReport\Domain\Exceptions\UnusableSettingsException;
use Modules\ActivityReport\Filament\Support\ReportTexts;

/**
 * Reads the form and turns what the service refuses into errors on the field it is about. The
 * fields' own rules refuse it first; only a report added meanwhile usually gets this far.
 */
trait SavesThroughReportService
{
    /**
     * @param  array<string, mixed>  $data
     * @param  callable(ActivityReportDataDTO): mixed  $write
     *
     * @throws ActivityReportNotFoundException left to the page
     * @throws ReportLockedException left to the page
     * @throws UnusableSettingsException left to the page
     * @throws ValidationException
     */
    private function saveThroughService(array $data, callable $write): void
    {
        try {
            $write(new ActivityReportDataDTO(
                fiscalYear: $this->text($data, 'fiscal_year'),
                startsOn: $this->text($data, 'starts_on'),
                endsOn: $this->text($data, 'ends_on'),
            ));
        } catch (PeriodOverlapsException $refused) {
            throw ValidationException::withMessages(['data.ends_on' => ReportTexts::overlaps($refused->other)]);
        } catch (InvalidReportPeriodException) {
            throw ValidationException::withMessages(['data.ends_on' => ReportTexts::text('validation.ends_before_it_starts')]);
        } catch (InvalidFiscalYearException) {
            throw ValidationException::withMessages(['data.fiscal_year' => ReportTexts::text('validation.fiscal_year')]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function text(array $data, string $key): string
    {
        $value = $data[$key] ?? '';

        return is_string($value) ? $value : '';
    }
}
