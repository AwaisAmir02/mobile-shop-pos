<?php

// Guide: Batches. Labels match the screen exactly.

return [
    'title' => 'Batches',
    'summary' => 'Academy batches and the teachers\' share of fees collected.',
    'sections' => [
        [
            'id' => 'batches',
            'heading' => 'Batches',
            'intro' => 'Each batch\'s monthly fee goes on the voucher of every family with a child in it.',
            'items' => [
                [
                    'label' => 'Add Batch',
                    'text' => 'Subject, teacher, days and time, monthly fee and the teacher\'s share %.',
                ],
            ],
        ],
        [
            'id' => 'share',
            'heading' => 'Teacher share',
            'intro' => 'Earned in the month each payment arrives, as a share of what was collected for the batch.',
            'items' => [
                [
                    'label' => 'Month',
                    'text' => 'The month to see. Payroll puts the same figure on the teacher\'s payslip as Fee share.',
                ],
            ],
        ],
    ],
];
