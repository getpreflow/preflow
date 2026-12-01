<?php

// Admin texts of the Analytics screen (preflow/analytics in Folio). A site changes single keys in its own lang/en/analytics-admin.php.
return [
    'screen' => ['label' => 'Analytics'],
    'off' => 'Analytics is off. To turn it on, set \'enabled\' => true in config/analytics.php.',
    'not_migrated' => 'The analytics tables do not exist yet. Run php preflow migrate to create them.',
    'period' => [
        'label' => 'Period',
        'from' => 'From',
        'to' => 'To',
        'apply' => 'Apply',
        'today' => 'Today',
        '7d' => 'Last 7 days',
        '30d' => 'Last 30 days',
        'month' => 'This month',
        'last-month' => 'Last month',
        '12m' => 'Last 12 months',
        'custom' => 'Custom period',
        'problem' => [
            'order' => 'The start date is after the end date. Showing the last 30 days.',
            'length' => 'A period can be at most 366 days. Showing the last 30 days.',
            'date' => 'Enter the dates as year-month-day. Showing the last 30 days.',
            'future' => 'The end date is in the future. Showing the last 30 days.',
        ],
    ],
    'metric' => [
        'label' => 'Count',
        'visitors' => 'Visitors',
        'visits' => 'Visits',
        'page_views' => 'Page views',
    ],
    'extension' => ['label' => 'Analytics'],
];
