<?php

// Guide (Roman Urdu): Library: Rules & Fines. Labels match the screen exactly.

return [
    'title' => 'Library: Rules & Fines',
    'summary' => 'Kitab kitne din ke liye, student kitni rakh sakta hai, aur late fine.',
    'sections' => [
        [
            'id' => 'loans',
            'heading' => 'Kitab dena',
            'items' => [
                [
                    'label' => 'A book goes out for (days)',
                    'text' => 'Har nayi kitab ki due date.',
                ],
                [
                    'label' => 'Books a student may have',
                    'text' => '0 ka matlab koi had nahin.',
                ],
                [
                    'label' => 'Renewals per loan',
                    'text' => 'Wapas aane se pehle kitni dafa renew ho sakti hai.',
                ],
            ],
        ],
        [
            'id' => 'fines',
            'heading' => 'Late fine',
            'items' => [
                [
                    'label' => 'Charge a fine when a book comes back late',
                    'text' => 'Fee vouchers chahiye: fine family ke agle voucher par lagta hai.',
                ],
                [
                    'label' => 'Free days after the due date',
                    'text' => 'In dinon ka fine nahin. Fine in ke baad ke dinon ka.',
                ],
                [
                    'label' => 'Fine per day late (Rs)',
                    'text' => 'Free dinon ke baad har din ka.',
                ],
                [
                    'label' => 'Most fine for one book (Rs)',
                    'text' => 'Had na chahiye to khali chhor dein.',
                ],
            ],
        ],
    ],
];
