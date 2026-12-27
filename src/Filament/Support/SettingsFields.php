<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Filament\Support;

use Closure;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Modules\ActivityReport\Domain\Exceptions\InvalidSettingsException;
use Modules\ActivityReport\Domain\Settings\ReportSettings;
use Modules\ActivityReport\Domain\Settings\SettingsProblem;
use Modules\ActivityReport\Domain\Texts\BoardTexts;

/**
 * The settings in a form. Of the age bands only where the second one and the rest start is written: the
 * first always starts at 0. Their order does not matter, and below it is said how they turn out.
 */
final class SettingsFields
{
    public const string AGES = 'ages';

    private const string AGE = 'age';

    private const string START_MONTH = 'start_month';

    private const string INTRODUCTION = 'introduction';

    /**
     * @param  Closure(): bool  $isBroken  whether what is stored is no good
     * @return list<Component>
     */
    public static function all(Closure $isBroken): array
    {
        return [
            Callout::make(self::text('broken'))
                ->description(self::text('broken_help'))
                ->danger()
                ->visible($isBroken),
            Section::make(self::text('year'))
                ->schema([
                    Select::make(self::START_MONTH)
                        ->label(self::text('start_month'))
                        ->helperText(self::text('start_month_help'))
                        ->options(self::months())
                        ->selectablePlaceholder(false)
                        ->native(false)
                        ->required(),
                ]),
            Section::make(self::text('ages'))
                ->description(self::text('ages_help'))
                ->schema([
                    Repeater::make(self::AGES)
                        ->label(self::text('ages_start'))
                        ->helperText(self::text('ages_start_help'))
                        ->simple(
                            TextInput::make(self::AGE)
                                ->label(self::text('age'))
                                // A repeater of one field does not show its label, nor say it
                                ->extraInputAttributes(['aria-label' => self::text('age')])
                                ->suffix(self::text('age_unit'))
                                ->integer()
                                ->minValue(1)
                                ->maxValue(ReportSettings::MAX_AGE)
                                ->required()
                                ->live(onBlur: true),
                        )
                        ->addActionLabel(self::text('ages_add'))
                        ->reorderable(false)
                        ->defaultItems(0)
                        ->maxItems(ReportSettings::MAX_AGE_BANDS - 1)
                        // How they turn out is said outside the list
                        ->partiallyRenderAfterActionsCalled(false),
                    TextEntry::make('bands')
                        ->label(self::text('ages_result'))
                        ->state(static fn (Get $get): array => self::bands($get(self::AGES)))
                        ->listWithLineBreaks()
                        // It changes while the ages are written
                        ->extraAttributes(['aria-live' => 'polite']),
                ])
                ->columns(['default' => 1, 'md' => 2]),
            Section::make(self::text('introduction'))
                ->description(self::text('introduction_help'))
                ->schema([
                    // The section already says it: its label is only for a screen reader
                    Textarea::make(self::INTRODUCTION)->label(self::text('introduction'))->hiddenLabel()->rows(8)->maxLength(BoardTexts::MAX_INTRODUCTION),
                ]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function fill(ReportSettings $settings): array
    {
        return [
            self::START_MONTH => $settings->startMonth,
            self::AGES => array_slice($settings->ageBands->starts, 1),
            self::INTRODUCTION => $settings->introduction,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws InvalidSettingsException
     */
    public static function read(array $data): ReportSettings
    {
        $introduction = $data[self::INTRODUCTION] ?? null;

        return new ReportSettings(
            self::starts($data[self::AGES] ?? null),
            is_numeric($data[self::START_MONTH] ?? null) ? (int) $data[self::START_MONTH] : 0,
            is_string($introduction) ? $introduction : null,
        );
    }

    /**
     * The field a problem is about
     */
    public static function about(SettingsProblem $problem): string
    {
        return match ($problem) {
            SettingsProblem::AgeBands, SettingsProblem::TooManyAgeBands => self::AGES,
            SettingsProblem::StartMonth => self::START_MONTH,
            SettingsProblem::Introduction, SettingsProblem::IntroductionTooLong => self::INTRODUCTION,
        };
    }

    public static function problem(SettingsProblem $problem): string
    {
        return self::text('problems.'.$problem->value, ['max' => (string) (ReportSettings::MAX_AGE_BANDS - 1), 'age' => (string) ReportSettings::MAX_AGE]);
    }

    /**
     * @param  array<string, string>  $replace
     */
    public static function text(string $key, array $replace = []): string
    {
        return (string) __('activity-report::messages.settings.'.$key, $replace);
    }

    /**
     * How the bands written so far turn out, or what is wrong with them
     *
     * @return list<string>
     */
    private static function bands(mixed $written): array
    {
        try {
            $settings = new ReportSettings(self::starts($written));
        } catch (InvalidSettingsException $refused) {
            return [self::problem($refused->problem)];
        }

        return array_map(static fn (array $band): string => DraftTexts::ageBand($band['from'], $band['to']), $settings->ageBands->ranges());
    }

    /**
     * From 0 and in order. A blank is none yet.
     *
     * @return list<int>
     */
    private static function starts(mixed $written): array
    {
        $starts = [0];

        foreach (is_array($written) ? $written : [] as $age) {
            $age = is_array($age) ? $age[self::AGE] ?? null : $age;

            if (is_numeric($age)) {
                $starts[] = (int) $age;
            }
        }

        sort($starts);

        return $starts;
    }

    /**
     * @return array<int, string>
     */
    private static function months(): array
    {
        $months = [];

        foreach (range(1, 12) as $month) {
            $months[$month] = self::text('months.'.$month);
        }

        return $months;
    }
}
