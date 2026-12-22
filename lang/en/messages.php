<?php

declare(strict_types=1);

return [
    'title' => 'Activity report',

    'permissions' => [
        'manage' => 'Manage activity reports',
        'manage_description' => 'See, create, edit and delete the activity reports in the panel. Without this permission they are not shown.',
    ],

    'reports' => [
        'navigation' => 'Activity reports',
        'model' => [
            'singular' => 'activity report',
            'plural' => 'activity reports',
        ],
        'fields' => [
            'fiscal_year' => 'Fiscal year',
            'starts_on' => 'Period start',
            'ends_on' => 'Period end',
            'period' => 'Period',
            'status' => 'Status',
            'generated_at' => 'Last generated',
        ],
        'helpers' => [
            'fiscal_year' => 'Filled in with the years of the period until you write another, such as “Season 2026-2027”.',
            'ends_on' => 'This day is part of the report too. Two reports cannot share any day.',
        ],
        'statuses' => [
            'draft' => 'Draft',
            'generating' => 'Generating',
            'closed' => 'Closed',
        ],
        'never_generated' => 'Not generated',
        'validation' => [
            'fiscal_year' => 'Write the fiscal year on a single line, without control characters.',
            'ends_before_it_starts' => 'The period cannot end before it starts.',
            'overlaps' => 'The period overlaps the one of the report “:year” (:period).',
        ],
        'edit_refused' => 'The report is no longer a draft and cannot be edited',
        'delete' => [
            'description' => 'The report is deleted with everything in it and cannot be recovered.',
            'confirmation' => 'I understand the report is deleted forever',
            'confirmation_missing' => 'Tick the box to delete the report.',
            'refused' => 'The report is being generated and cannot be deleted',
        ],
    ],
];
