<?php

// Guide: Quality Problems. Labels match the screen exactly.

return [
    'title' => 'Quality Problems',
    'summary' => 'A log of what went wrong, why, what was done and who sees it through.',
    'sections' => [
        [
            'id' => 'log',
            'heading' => 'The log',
            'items' => [
                [
                    'label' => 'Log a Problem',
                    'text' => 'What went wrong, the day it was found, and optionally the product, the supplier and who sees it through.',
                ],
                [
                    'label' => 'Action taken',
                    'text' => 'What was done about it. A problem can only be closed once this is filled in.',
                ],
                [
                    'label' => 'Close',
                    'text' => 'Marks it dealt with. Reopen brings it back to the open list.',
                ],
            ],
        ],
    ],
];
