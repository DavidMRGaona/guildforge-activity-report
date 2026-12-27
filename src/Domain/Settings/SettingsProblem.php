<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Settings;

/**
 * Why some settings cannot be
 */
enum SettingsProblem: string
{
    case AgeBands = 'age_bands';

    case TooManyAgeBands = 'too_many_age_bands';

    case StartMonth = 'start_month';

    case Introduction = 'introduction';

    case IntroductionTooLong = 'introduction_too_long';
}
