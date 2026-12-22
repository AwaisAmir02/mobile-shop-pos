<?php

// Guide: Maintenance Job. Labels match the screen exactly.

return [
    'title' => 'Maintenance Job',
    'summary' => 'One job: the days the machine was down, the spare parts used, and finishing or cancelling it.',
    'sections' => [
        [
            'id' => 'job',
            'heading' => 'The job',
            'items' => [
                [
                    'label' => 'Down from',
                    'text' => 'The first day it could not run. Those days show as shut on the capacity board and plan nothing there.',
                ],
                [
                    'label' => 'Back on',
                    'text' => 'The day it ran again. Blank while it is down; marking the job done fills in the day it was done.',
                ],
            ],
        ],
        [
            'id' => 'parts',
            'heading' => 'Spare parts',
            'items' => [
                [
                    'label' => 'Take from stock',
                    'text' => 'The part leaves stock from its batches like a material issued, and posts at its cost as a Repairs & Maintenance expense. No cash moves: it was paid for when bought.',
                ],
                [
                    'label' => 'Put back',
                    'text' => 'Returns the part to the batch it came from and cancels its expense. Parts can only be changed here, not under Expenses.',
                ],
            ],
        ],
        [
            'id' => 'finish',
            'heading' => 'Finishing',
            'items' => [
                [
                    'label' => 'Mark as done',
                    'text' => 'Closes the job. A planned job\'s schedule counts again from the day it was done.',
                ],
                [
                    'label' => 'Cancel job',
                    'text' => 'Every part goes back to stock and its expense is cancelled; the machine no longer counts as down.',
                ],
            ],
        ],
    ],
];
