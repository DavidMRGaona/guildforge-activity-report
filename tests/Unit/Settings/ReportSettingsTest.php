<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Unit\Settings;

use Modules\ActivityReport\Domain\Exceptions\InvalidSettingsException;
use Modules\ActivityReport\Domain\Settings\ReportSettings;
use Modules\ActivityReport\Domain\Settings\SettingsProblem;
use Modules\ActivityReport\Domain\Texts\BoardTexts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReportSettingsTest extends TestCase
{
    public function test_without_anything_stored_they_are_the_ones_of_the_release(): void
    {
        $settings = ReportSettings::fromStored([]);

        $this->assertSame([['from' => 0, 'to' => 13], ['from' => 14, 'to' => 30], ['from' => 31, 'to' => null]], $settings->ageBands->ranges());
        $this->assertSame(1, $settings->startMonth);
        $this->assertNull($settings->introduction);
        $this->assertSame($settings->toStored(), new ReportSettings()->toStored());
    }

    /**
     * Two places say the defaults: the file the core reads and the class
     */
    public function test_the_release_defaults_of_the_module_are_the_same(): void
    {
        $this->assertSame(new ReportSettings()->toStored(), require __DIR__.'/../../../config/settings.php');
    }

    public function test_what_is_stored_reads_back_the_same(): void
    {
        $settings = new ReportSettings([0, 18, 65], 9, 'Una asociación juvenil.');

        $this->assertSame(['age_bands' => [0, 18, 65], 'fiscal_year_start_month' => 9, 'introduction' => 'Una asociación juvenil.'], $settings->toStored());
        $this->assertSame($settings->toStored(), ReportSettings::fromStored($settings->toStored())->toStored());
    }

    public function test_the_introduction_is_cleaned_as_the_one_of_a_report(): void
    {
        $written = "  <b>Uno</b>\u{200B}\n\n\n\nDos\u{202E}  ";

        $this->assertSame("<b>Uno</b>\n\nDos", new ReportSettings(introduction: $written)->introduction);
        $this->assertSame(new BoardTexts($written)->introduction, new ReportSettings(introduction: $written)->introduction);
        $this->assertNull(new ReportSettings(introduction: " \n\u{200B}")->introduction);
        $this->assertSame(BoardTexts::MAX_INTRODUCTION, mb_strlen((string) new ReportSettings(introduction: str_repeat('ñ', BoardTexts::MAX_INTRODUCTION))->introduction));
    }

    /**
     * @param  list<int>  $ages
     */
    #[DataProvider('bandsThatCannotBe')]
    public function test_it_refuses_bands_that_cannot_be(array $ages, SettingsProblem $problem): void
    {
        try {
            new ReportSettings($ages);
            $this->fail('It should be refused');
        } catch (InvalidSettingsException $refused) {
            $this->assertSame($problem, $refused->problem);
        }
    }

    /**
     * @return array<string, array{list<int>, SettingsProblem}>
     */
    public static function bandsThatCannotBe(): array
    {
        return [
            'none' => [[], SettingsProblem::AgeBands],
            'not from 0' => [[14, 31], SettingsProblem::AgeBands],
            'out of order' => [[0, 31, 14], SettingsProblem::AgeBands],
            'the same twice' => [[0, 14, 14], SettingsProblem::AgeBands],
            'below 0' => [[0, -3], SettingsProblem::AgeBands],
            'an age nobody has' => [[0, 101], SettingsProblem::AgeBands],
            'six of them' => [[0, 10, 20, 30, 40, 50], SettingsProblem::TooManyAgeBands],
        ];
    }

    public function test_five_bands_and_a_single_one_are_right(): void
    {
        $this->assertCount(5, new ReportSettings([0, 14, 18, 31, 100])->ageBands->ranges());
        $this->assertSame([['from' => 0, 'to' => null]], new ReportSettings([0])->ageBands->ranges());
    }

    public function test_it_refuses_a_month_that_is_none_and_too_long_an_introduction(): void
    {
        foreach ([[0, null, SettingsProblem::StartMonth], [13, null, SettingsProblem::StartMonth], [1, str_repeat('a', BoardTexts::MAX_INTRODUCTION + 1), SettingsProblem::IntroductionTooLong]] as [$month, $introduction, $problem]) {
            try {
                new ReportSettings(startMonth: $month, introduction: $introduction);
                $this->fail($problem->value.' should be refused');
            } catch (InvalidSettingsException $refused) {
                $this->assertSame($problem, $refused->problem);
            }
        }
    }

    /**
     * Never read as the defaults: a report would come out with other bands and nobody would know
     *
     * @param  array<array-key, mixed>  $stored
     */
    #[DataProvider('storedWrong')]
    public function test_something_stored_wrong_is_refused(array $stored): void
    {
        $this->expectException(InvalidSettingsException::class);

        ReportSettings::fromStored($stored);
    }

    /**
     * @return array<string, array{array<array-key, mixed>}>
     */
    public static function storedWrong(): array
    {
        return [
            'bands that are nothing' => [['age_bands' => null]],
            'bands that are no list' => [['age_bands' => ['a' => 0, 'b' => 14]]],
            'an age that is no number' => [['age_bands' => [0, '14']]],
            'bands out of order' => [['age_bands' => [0, 31, 14]]],
            'a month in words' => [['fiscal_year_start_month' => 'enero']],
            'a month written as a text' => [['fiscal_year_start_month' => '3']],
            'a month that is nothing' => [['fiscal_year_start_month' => null]],
            'an introduction that is no text' => [['introduction' => ['a']]],
        ];
    }

    /**
     * To mend them in the settings page
     */
    public function test_of_what_is_stored_wrong_the_rest_is_kept(): void
    {
        $this->assertSame(
            ['age_bands' => [0, 14, 31], 'fiscal_year_start_month' => 9, 'introduction' => 'Hola'],
            ReportSettings::whatCanBeRead(['age_bands' => [5], 'fiscal_year_start_month' => 9, 'introduction' => 'Hola'])->toStored(),
        );
        $this->assertSame(
            ['age_bands' => [0, 18], 'fiscal_year_start_month' => 1, 'introduction' => null],
            ReportSettings::whatCanBeRead(['age_bands' => [0, 18], 'fiscal_year_start_month' => 13, 'introduction' => 3])->toStored(),
        );
    }
}
