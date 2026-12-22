<?php

// Guide: Retainers. Labels match the screen exactly.

return [
    'title' => 'Retainers',
    'summary' => 'A fixed amount billed to a client every month, by itself.',
    'sections' => [
        [
            'id' => 'retainers',
            'heading' => 'Retainers',
            'items' => [
                [
                    'label' => 'New Retainer',
                    'text' => 'The client, what it is for, the monthly amount and the day it bills. Each month\'s invoice is made on that day, unpaid, with your sales tax.',
                ],
                [
                    'label' => 'Bill now',
                    'text' => 'Bills a month that is due now, instead of waiting for the daily run.',
                ],
                [
                    'label' => 'Bill again',
                    'text' => 'After a month\'s invoice was cancelled, bills that month again. A cancelled month is never billed again by itself.',
                ],
                [
                    'label' => 'Hours included',
                    'text' => 'How many hours a month the fee covers. Hours logged on the retainer in Timesheets count against it. Leave it blank if hours don\'t matter.',
                ],
                [
                    'label' => 'Carry over up to',
                    'text' => 'Unused hours are gone when the month ends, unless you fill this in. Then up to that many carry into the next month only, from a month that was billed.',
                ],
                [
                    'label' => 'Charge or not',
                    'text' => 'Shows when a finished month went over its hours. Approve all, some or none. What you approve goes on the next invoice; nothing is charged without this. Those hours can\'t be changed after, unless you press Undo before the invoice.',
                ],
                [
                    'label' => 'Bill extra hours',
                    'text' => 'Bills approved extra hours on their own when the retainer has ended, is paused, or has no more invoices coming.',
                ],
                [
                    'label' => 'Pause',
                    'text' => 'Stops billing until you resume. End stops it for good.',
                ],
            ],
        ],
    ],
];
