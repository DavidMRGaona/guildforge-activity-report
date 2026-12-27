<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Settings;

use App\Domain\Authorization\ValueObjects\AgeBands;
use InvalidArgumentException;
use Modules\ActivityReport\Domain\Exceptions\InvalidSettingsException;
use Modules\ActivityReport\Domain\Exceptions\InvalidTextsException;
use Modules\ActivityReport\Domain\Texts\BoardTexts;

/**
 * What the board decides once for every report: the age bands its members are counted in, the month its
 * fiscal year starts in and the introduction new reports start with
 */
final readonly class ReportSettings
{
    /** The core allows more, but in many narrow bands a figure would tell the age of somebody */
    public const int MAX_AGE_BANDS = 5;

    public const int MAX_AGE = 100;

    /** Up to 13, 14 to 30 and 31 or more: what the registers of youth associations ask for */
    private const array AGE_BANDS = [0, 14, 31];

    private const int JANUARY = 1;

    private const string STORED_AGE_BANDS = 'age_bands';

    private const string STORED_START_MONTH = 'fiscal_year_start_month';

    private const string STORED_INTRODUCTION = 'introduction';

    public AgeBands $ageBands;

    public ?string $introduction;

    /**
     * @param  list<int>  $ages  the one each band starts at, from 0 and going up
     *
     * @throws InvalidSettingsException
     */
    public function __construct(
        array $ages = self::AGE_BANDS,
        public int $startMonth = self::JANUARY,
        ?string $introduction = null,
    ) {
        $this->ageBands = $this->bands($ages);
        $this->introduction = $this->introduction($introduction);

        if ($startMonth < 1 || $startMonth > 12) {
            throw InvalidSettingsException::because(SettingsProblem::StartMonth);
        }
    }

    /**
     * What was never stored takes its default. What was stored wrong is refused, never replaced.
     *
     * @param  array<array-key, mixed>  $stored
     *
     * @throws InvalidSettingsException
     */
    public static function fromStored(array $stored): self
    {
        $stored += new self()->toStored();
        $ages = $stored[self::STORED_AGE_BANDS];
        $startMonth = $stored[self::STORED_START_MONTH];
        $introduction = $stored[self::STORED_INTRODUCTION];

        return new self(
            is_array($ages) && array_is_list($ages) && array_all($ages, static fn (mixed $age): bool => is_int($age)) ? $ages : throw InvalidSettingsException::because(SettingsProblem::AgeBands),
            is_int($startMonth) ? $startMonth : throw InvalidSettingsException::because(SettingsProblem::StartMonth),
            $introduction === null || is_string($introduction) ? $introduction : throw InvalidSettingsException::because(SettingsProblem::Introduction),
        );
    }

    /**
     * To mend them: what is right as it is, and the default of the rest
     *
     * @param  array<array-key, mixed>  $stored
     */
    public static function whatCanBeRead(array $stored): self
    {
        $readable = [];

        foreach ([self::STORED_AGE_BANDS, self::STORED_START_MONTH, self::STORED_INTRODUCTION] as $key) {
            try {
                $readable += array_key_exists($key, $stored) ? [$key => self::fromStored([$key => $stored[$key]])->toStored()[$key]] : [];
            } catch (InvalidSettingsException) {
                // Its default
            }
        }

        return self::fromStored($readable);
    }

    /**
     * @return array{age_bands: list<int>, fiscal_year_start_month: int, introduction: string|null}
     */
    public function toStored(): array
    {
        return [
            self::STORED_AGE_BANDS => $this->ageBands->starts,
            self::STORED_START_MONTH => $this->startMonth,
            self::STORED_INTRODUCTION => $this->introduction,
        ];
    }

    /**
     * @param  list<int>  $ages
     */
    private function bands(array $ages): AgeBands
    {
        if (count($ages) > self::MAX_AGE_BANDS) {
            throw InvalidSettingsException::because(SettingsProblem::TooManyAgeBands);
        }

        if (array_any($ages, static fn (int $age): bool => $age > self::MAX_AGE)) {
            throw InvalidSettingsException::because(SettingsProblem::AgeBands);
        }

        try {
            return AgeBands::startingAt(...$ages);
        } catch (InvalidArgumentException) {
            throw InvalidSettingsException::because(SettingsProblem::AgeBands);
        }
    }

    /**
     * Cleaned and measured as the one of a report, which it will be
     */
    private function introduction(?string $written): ?string
    {
        try {
            return new BoardTexts($written)->introduction;
        } catch (InvalidTextsException) {
            throw InvalidSettingsException::because(SettingsProblem::IntroductionTooLong);
        }
    }
}
