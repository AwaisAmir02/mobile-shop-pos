<?php

// Guide: Fee Setup. Labels match the screen exactly.

return [
    'title' => 'Fee Setup',
    'summary' => 'The kinds of fee, what each class pays, the due day and the late fine.',
    'sections' => [
        [
            'id' => 'fees',
            'heading' => 'Fees',
            'intro' => 'Changes apply to vouchers issued after them.',
            'items' => [
                [
                    'label' => 'Add Fee',
                    'text' => 'Every month, in chosen months, or once when added by hand.',
                ],
                [
                    'label' => 'Late fine (Rs)',
                    'text' => 'Once per voucher not paid by its due date, on the next voucher.',
                ],
            ],
        ],
    ],
];
