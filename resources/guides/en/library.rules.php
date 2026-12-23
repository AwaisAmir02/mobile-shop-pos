<?php

// Guide: Library: Rules & Fines. Labels match the screen exactly.

return [
    'title' => 'Library: Rules & Fines',
    'summary' => 'How long a book goes out for, how many a student may have, and the late fine.',
    'sections' => [
        [
            'id' => 'loans',
            'heading' => 'Loans',
            'items' => [
                [
                    'label' => 'A book goes out for (days)',
                    'text' => 'The due date on each new loan.',
                ],
                [
                    'label' => 'Books a student may have',
                    'text' => '0 means no limit.',
                ],
                [
                    'label' => 'Renewals per loan',
                    'text' => 'How many times a book may be renewed before it must come back.',
                ],
            ],
        ],
        [
            'id' => 'fines',
            'heading' => 'Late fines',
            'items' => [
                [
                    'label' => 'Charge a fine when a book comes back late',
                    'text' => "Needs fee vouchers: the fine goes on the family's next voucher.",
                ],
                [
                    'label' => 'Free days after the due date',
                    'text' => 'No fine for these days. The fine counts the days after them.',
                ],
                [
                    'label' => 'Fine per day late (Rs)',
                    'text' => 'Charged for each day after the free days.',
                ],
                [
                    'label' => 'Most fine for one book (Rs)',
                    'text' => 'Leave blank for no cap.',
                ],
            ],
        ],
    ],
];
