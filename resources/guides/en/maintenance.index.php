<?php

// Guide: Maintenance. Labels match the screen exactly.

return [
    'title' => 'Maintenance',
    'summary' => 'What is done on each machine and how often, how soon each is due, and breakdowns as they happen.',
    'sections' => [
        [
            'id' => 'schedules',
            'heading' => 'Schedules',
            'items' => [
                [
                    'label' => 'New schedule',
                    'text' => 'A task on a machine, like Oil change, every so many days, every so many units made, or whichever comes first.',
                ],
                [
                    'label' => 'Or units made',
                    'text' => 'Counted from production runs of the products whose routing goes through that machine, rejects included. It needs a routing through the machine (Capacity); otherwise use days.',
                ],
                [
                    'label' => 'Last done on',
                    'text' => 'Where the count starts. Finishing a job from the schedule moves it to that day.',
                ],
                [
                    'label' => 'Due now',
                    'text' => 'Past its days or its units. Due soon is within a week, or in its last tenth of units. The owner gets one email for each.',
                ],
            ],
        ],
        [
            'id' => 'jobs',
            'heading' => 'Jobs',
            'items' => [
                [
                    'label' => 'Start job',
                    'text' => 'Opens a planned job for the schedule, to record parts and downtime and mark it done.',
                ],
                [
                    'label' => 'Report a breakdown',
                    'text' => 'Opens a job for a machine that broke. Down from takes it off the capacity board from that day until it is back.',
                ],
            ],
        ],
    ],
];
