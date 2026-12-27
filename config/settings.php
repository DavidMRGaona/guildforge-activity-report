<?php

declare(strict_types=1);

/*
 * Release defaults of the settings, the ones of Domain\Settings\ReportSettings. What the panel saves is
 * in the settings table (module_settings:activity-report), written only through
 * ReportSettingsServiceInterface.
 */
return [
    // The age each band of members starts at
    'age_bands' => [0, 14, 31],

    // The month (1-12) the fiscal year starts in
    'fiscal_year_start_month' => 1,

    // Copied to each new report
    'introduction' => null,
];
