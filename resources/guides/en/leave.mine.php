<?php

// Guide: My Leave. Labels match the screen exactly.

return [
    'title' => 'My Leave',
    'summary' => 'Ask for leave, see how many days you have left this year, and follow what was decided.',
    'sections' => [
        [
            'id' => 'ask',
            'heading' => 'Asking',
            'intro' => 'Your request waits until a manager approves or rejects it.',
            'items' => [
                [
                    'label' => 'Ask',
                    'text' => 'Choose the kind of leave and the days. Half a day is for a single day.',
                ],
                [
                    'label' => 'Withdraw',
                    'text' => 'Takes back a request, or leave that hasn\'t started yet.',
                ],
            ],
        ],
    ],
];
