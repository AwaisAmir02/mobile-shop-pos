<?php

// Guide (Roman Urdu): Fee Setup. Labels match the screen exactly.

return [
    'title' => 'Fee Setup',
    'summary' => 'Fees ki qismein, har class kitna deti hai, due din aur der ka jurmana.',
    'sections' => [
        [
            'id' => 'fees',
            'heading' => 'Fees',
            'intro' => 'Tabdeeli baad mein banne wale vouchers par lagti hai.',
            'items' => [
                [
                    'label' => 'Add Fee',
                    'text' => 'Har mahine, chune hue mahinon mein, ya ek dafa haath se.',
                ],
                [
                    'label' => 'Late fine (Rs)',
                    'text' => 'Har voucher par ek dafa jo due date tak ada na ho, agle voucher par.',
                ],
                [
                    'label' => 'Bank challan',
                    'text' => 'Fees jama karne ka bank account, aur 1Bill prefix agar bank ne diya ho. Koi bhi set ho to har voucher par challan number chhapta hai jo walidain bank mein batate hain, aur voucher us se dhoond sakte hain. Payment mili ho to khud darj karein.',
                ],
                [
                    'label' => 'Each semester',
                    'text' => 'Semesters wali classes ki fee, semester ke Fees tab se voucher banta hai. Per credit hour tick karein to class ki raqam har registered credit hour par lagti hai.',
                    'tool' => 'semesters',
                ],
            ],
        ],
    ],
];
