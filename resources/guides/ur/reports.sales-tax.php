<?php

// Guide (Roman Urdu): Sales Tax Register. Labels match the screen exactly.

return [
    'title' => 'Sales Tax Register',
    'summary' => 'Har sales tax invoice, line ba line, return file karne ke liye.',
    'sections' => [
        [
            'id' => 'register',
            'heading' => 'Register',
            'items' => [
                [
                    'label' => 'Tax invoice',
                    'text' => 'Har tax wale bill ko apni series ka agla number (STI-) milta hai. Cancel hone wala apna number rakhta hai, nishan ke saath, ginti mein nahin aata.',
                ],
                [
                    'label' => 'Value excl. tax',
                    'text' => 'Discount ke baad har line ka hissa, tax ke baghair. Lines mil kar bill ke barabar hoti hain.',
                ],
                [
                    'label' => 'Export',
                    'text' => 'Excel mein har line ke saath kharidar ka NTN ya CNIC, STRN, province aur HS code hota hai. Products par HS code aur business customers par province daalein.',
                ],
            ],
        ],
    ],
];
