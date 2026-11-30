<?php

// Guide: Fee Vouchers. Labels match the screen exactly.

return [
    'title' => 'Fee Vouchers',
    'summary' => 'Monthly fee vouchers, one per family, kept apart from Sales.',
    'sections' => [
        [
            'id' => 'issue',
            'heading' => 'Issuing',
            'intro' => 'A whole class or the school at once.',
            'items' => [
                [
                    'label' => 'Issue Vouchers',
                    'text' => 'Bills each family for the month; a child already billed is not billed again.',
                ],
                [
                    'label' => 'Print',
                    'text' => 'One page per family, parent copy and school copy.',
                ],
            ],
        ],
        [
            'id' => 'follow',
            'heading' => 'Following up',
            'intro' => 'Who is behind, and each class\'s month.',
            'items' => [
                [
                    'label' => 'Defaulters',
                    'text' => 'Families with a voucher past its due date.',
                ],
                [
                    'label' => 'Class-wise',
                    'text' => 'Billed, collected and owed for each class.',
                ],
            ],
        ],
    ],
];
