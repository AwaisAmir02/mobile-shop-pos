<?php

// Guide: Staff Leave. Labels match the screen exactly.

return [
    'title' => 'Staff Leave',
    'summary' => 'Your own kinds of leave, how many days each person gets a year, and the requests waiting for a yes or no.'
        .' Approved leave shows on Staff Attendance and keeps the person off bookings.',
    'sections' => [
        [
            'id' => 'requests',
            'heading' => 'Requests',
            'intro' => 'Staff with a login ask from My Leave; you can also record leave for anyone.',
            'items' => [
                [
                    'label' => 'Record leave',
                    'text' => 'Leave for someone who asked in person. It still waits for Approve, like any request.',
                ],
                [
                    'label' => 'Approve',
                    'text' => 'Checks the days left this year first. Leave of a paid type counts as a day worked on a daily-wage payslip.',
                ],
                [
                    'label' => 'Reject',
                    'text' => 'Say why if you like; the person sees it on My Leave.',
                ],
                [
                    'label' => 'Call off',
                    'text' => 'Cancels leave that hasn\'t started yet and gives the days back.',
                ],
            ],
        ],
        [
            'id' => 'balances',
            'heading' => 'Balances',
            'intro' => 'Days left this year (January to December) for each person and kind of leave.',
            'items' => [
                [
                    'label' => 'Days this year',
                    'text' => 'Tap a number to give one person a different allowance this year. Leave it blank to go back to the leave type\'s days.',
                ],
            ],
        ],
        [
            'id' => 'types',
            'heading' => 'Leave types',
            'intro' => 'Annual, sick, casual: whatever your shop uses.',
            'items' => [
                [
                    'label' => 'Add a leave type',
                    'text' => 'Give it the days a year everyone gets, or leave that blank for no limit.',
                ],
                [
                    'label' => 'Paid leave (counts as a day worked on a daily wage)',
                    'text' => 'A monthly salary is not cut for unpaid leave by itself: add a deduction on the payslip if you take it off.',
                ],
            ],
        ],
    ],
];
