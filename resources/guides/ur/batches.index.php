<?php

// Guide (Roman Urdu): Batches. Labels match the screen exactly.

return [
    'title' => 'Batches',
    'summary' => 'Academy ke batches aur jama hui fees mein teachers ka hissa.',
    'sections' => [
        [
            'id' => 'batches',
            'heading' => 'Batches',
            'intro' => 'Har batch ki monthly fee us mein parhne wale har bacche ki family ke voucher par aati hai.',
            'items' => [
                [
                    'label' => 'Add Batch',
                    'text' => 'Subject, teacher, din aur time, monthly fee aur teacher ka hissa %.',
                ],
            ],
        ],
        [
            'id' => 'share',
            'heading' => 'Teacher share',
            'intro' => 'Jis mahine payment aaye usi mahine, batch ke liye jama raqam ka hissa.',
            'items' => [
                [
                    'label' => 'Month',
                    'text' => 'Kaunsa mahina dekhna hai. Payroll yehi raqam teacher ki payslip par Fee share ke naam se dalta hai.',
                ],
            ],
        ],
    ],
];
