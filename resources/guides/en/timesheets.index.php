<?php

// Guide: Timesheets. Labels match the screen exactly.

return [
    'title' => 'Timesheets',
    'summary' => 'Hours worked on projects, at what an hour of each person costs. They count against the project\'s profit; they pay nobody.',
    'sections' => [
        [
            'id' => 'log',
            'heading' => 'Log hours',
            'items' => [
                [
                    'label' => 'Who',
                    'text' => 'You log your own hours (your login must be linked to your staff record on Payroll). Whoever runs payroll can log anyone\'s.',
                ],
                [
                    'label' => 'Milestone',
                    'text' => 'Optional: which milestone of the project the work was for.',
                ],
                [
                    'label' => 'Remove',
                    'text' => 'Takes an entry out while its project is still open.',
                ],
            ],
        ],
        [
            'id' => 'cost',
            'heading' => 'What an hour costs',
            'items' => [
                [
                    'label' => 'What an hour costs',
                    'text' => 'Worked out from the salary (a monthly salary over 208 hours, a daily wage over 8) unless you set a figure. Hours already logged keep the cost they were logged at.',
                ],
            ],
        ],
    ],
];
