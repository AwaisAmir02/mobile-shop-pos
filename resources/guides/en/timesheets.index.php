<?php

// Guide: Timesheets. Labels match the screen exactly.

return [
    'title' => 'Timesheets',
    'summary' => 'Hours worked on projects and retainers, at what an hour of each person costs. They count against the profit; they pay nobody.',
    'sections' => [
        [
            'id' => 'log',
            'heading' => 'Log hours',
            'items' => [
                [
                    'label' => 'Who',
                    'text' => 'You log your own hours (your login must be linked to your staff record, on Staff or Payroll). Whoever runs payroll can log anyone\'s.',
                ],
                [
                    'label' => 'Project or retainer',
                    'text' => 'What the work was for. Hours on a retainer count against the hours it includes. A role limited to its own projects sees only those, and no retainers.',
                ],
                [
                    'label' => 'Milestone',
                    'text' => 'Optional: which milestone of the project the work was for. Where a project bills by the hour, hours on a milestone are part of its price and aren\'t billed again.',
                ],
                [
                    'label' => 'Task',
                    'text' => 'Optional: which task on the project the work was for. Shows when your plan has the task board.',
                ],
                [
                    'label' => 'Remove',
                    'text' => 'Takes an entry out while its project or retainer is still open and the hours aren\'t billed.',
                ],
            ],
        ],
        [
            'id' => 'cost',
            'needs' => 'payroll',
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
