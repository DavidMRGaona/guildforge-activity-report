<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Modules\ActivityReport\Application\Services\ActivityReportServiceInterface;
use Modules\ActivityReport\Application\Services\ReportSettingsServiceInterface;
use Modules\ActivityReport\Domain\Entities\ActivityReport;
use Modules\ActivityReport\Domain\Exceptions\InvalidFiscalYearException;
use Modules\ActivityReport\Domain\Exceptions\InvalidReportPeriodException;
use Modules\ActivityReport\Domain\ValueObjects\FiscalYear;
use Modules\ActivityReport\Domain\ValueObjects\ReportPeriod;
use Modules\ActivityReport\Infrastructure\Persistence\Eloquent\Models\ActivityReportModel;

/**
 * The fields of a report. The fiscal year follows the period while nobody writes another: the last
 * one suggested travels in a hidden field that is never saved, and is forgotten as soon as somebody
 * writes in the fiscal year, so not even a text equal to a later suggestion is replaced. Emptied, it
 * follows the period again from the next day changed. The period may be impossible for a moment,
 * between changing one day and the other; then nothing is suggested and the last suggestion stays.
 */
final class ReportFields
{
    private const string SUGGESTED = 'suggested_fiscal_year';

    /**
     * Said before anything is written: with them no report is created, and the days offered may be those of
     * another month
     */
    public static function unusableSettings(): Callout
    {
        return Callout::make(SettingsFields::text('broken'))
            ->description(ReportTexts::text('create_refused_help'))
            ->danger()
            ->columnSpanFull()
            ->visible(static fn (string $operation): bool => $operation === 'create' && ! app(ReportSettingsServiceInterface::class)->forEditing()->isUsable);
    }

    public static function fiscalYear(): TextInput
    {
        return TextInput::make('fiscal_year')
            ->label(ReportTexts::text('fields.fiscal_year'))
            ->helperText(ReportTexts::text('helpers.fiscal_year'))
            ->default(static fn (): string => self::proposed()->suggestedFiscalYear())
            ->required()
            ->maxLength(FiscalYear::MAX_LENGTH)
            // On leaving the field: what was written is known before any day changes
            ->live(onBlur: true)
            ->afterStateUpdated(static fn (Set $set): mixed => $set(self::SUGGESTED, null))
            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                try {
                    FiscalYear::of(is_string($value) ? $value : '');
                } catch (InvalidFiscalYearException) {
                    $fail(ReportTexts::text('validation.fiscal_year'));
                }
            });
    }

    public static function startsOn(): DatePicker
    {
        return self::day('starts_on')
            ->default(static fn (): string => self::proposed()->startsOn->format('Y-m-d'));
    }

    /**
     * The errors about the period as a whole show here, on its last field
     */
    public static function endsOn(): DatePicker
    {
        return self::day('ends_on')
            ->helperText(ReportTexts::text('helpers.ends_on'))
            ->default(static fn (): string => self::proposed()->endsOn->format('Y-m-d'))
            ->rule(static fn (Get $get, ?ActivityReportModel $record): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                $startsOn = self::calendarDay($get('starts_on'));
                $endsOn = self::calendarDay($value);

                // Blank or unreadable days are refused by the rules of each field
                if ($startsOn === null || $endsOn === null) {
                    return;
                }

                if ($endsOn < $startsOn) {
                    $fail(ReportTexts::text('validation.ends_before_it_starts'));

                    return;
                }

                $other = self::service()->overlapping(ReportPeriod::fromDays($startsOn, $endsOn), $record?->id);

                if ($other instanceof ActivityReport) {
                    $fail(ReportTexts::overlaps($other));
                }
            });
    }

    /**
     * After the days, which it reads once they are filled in
     */
    public static function suggestedFiscalYear(): Hidden
    {
        return Hidden::make(self::SUGGESTED)
            ->dehydrated(false)
            ->afterStateHydrated(static function (Hidden $component, Get $get): void {
                $component->state(self::period($get)?->suggestedFiscalYear());
            });
    }

    private static function day(string $name): DatePicker
    {
        return DatePicker::make($name)
            ->label(ReportTexts::text('fields.'.$name))
            ->native(false)
            ->displayFormat('d/m/Y')
            ->required()
            ->live()
            ->afterStateUpdated(self::suggest(...));
    }

    private static function suggest(Get $get, Set $set): void
    {
        $current = $get('fiscal_year');
        $current = is_string($current) ? mb_trim($current) : '';

        if ($current !== '' && $current !== $get(self::SUGGESTED)) {
            return;
        }

        $suggestion = self::period($get)?->suggestedFiscalYear();

        if ($suggestion !== null) {
            $set('fiscal_year', $suggestion);
            $set(self::SUGGESTED, $suggestion);
        }
    }

    /**
     * The period typed so far; null while a day is missing or it ends before it starts
     */
    private static function period(Get $get): ?ReportPeriod
    {
        $startsOn = self::calendarDay($get('starts_on'));
        $endsOn = self::calendarDay($get('ends_on'));

        return $startsOn === null || $endsOn === null || $endsOn < $startsOn ? null : ReportPeriod::fromDays($startsOn, $endsOn);
    }

    /**
     * The day a picker holds as `Y-m-d`, which it may send with a time; null when it is not a day
     */
    private static function calendarDay(mixed $state): ?string
    {
        $day = is_string($state) ? substr($state, 0, 10) : '';

        try {
            return ReportPeriod::fromDays($day, $day)->startsOn->format('Y-m-d');
        } catch (InvalidReportPeriodException) {
            return null;
        }
    }

    /**
     * Asked once for the three fields
     */
    private static function proposed(): ReportPeriod
    {
        return once(static fn (): ReportPeriod => self::service()->proposedPeriod());
    }

    private static function service(): ActivityReportServiceInterface
    {
        return app(ActivityReportServiceInterface::class);
    }
}
