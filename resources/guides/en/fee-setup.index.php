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
                [
                    'label' => 'Bank challan',
                    'text' => 'Your bank account for fee deposits, and a 1Bill prefix if your bank gave one. With either set, every voucher prints a challan number that parents quote at the bank, and you can search vouchers by it. Mark payments received yourself.',
                ],
                [
                    'label' => 'Each semester',
                    'text' => 'A fee for classes taught in semesters, billed from the semester\'s Fees tab. Tick per credit hour to charge the class amount for every credit hour a student registers.',
                    'tool' => 'semesters',
                ],
            ],
        ],
    ],
];
