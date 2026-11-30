<?php

// Guide (Roman Urdu): Fee Vouchers. Labels match the screen exactly.

return [
    'title' => 'Fee Vouchers',
    'summary' => 'Mahana fee voucher, har khandan ka ek, Sales se alag.',
    'sections' => [
        [
            'id' => 'issue',
            'heading' => 'Voucher banana',
            'intro' => 'Poori class ya poora school ek saath.',
            'items' => [
                [
                    'label' => 'Issue Vouchers',
                    'text' => 'Har khandan ko mahine ka bill; jis bachay ka bill ban chuka dobara nahin banta.',
                ],
                [
                    'label' => 'Print',
                    'text' => 'Har khandan ka ek safha, walidain aur school ki copy.',
                ],
            ],
        ],
        [
            'id' => 'follow',
            'heading' => 'Peecha karna',
            'intro' => 'Kaun peeche hai, aur har class ka mahina.',
            'items' => [
                [
                    'label' => 'Defaulters',
                    'text' => 'Woh khandan jin ka voucher due date se guzar gaya.',
                ],
                [
                    'label' => 'Class-wise',
                    'text' => 'Har class ka bill, wusooli aur baqaya.',
                ],
            ],
        ],
    ],
];
