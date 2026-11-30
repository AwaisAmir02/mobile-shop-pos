<?php

// Guide: Fee Voucher. Labels match the screen exactly.

return [
    'title' => 'Fee Voucher',
    'summary' => 'One voucher: its fees child by child, what was paid, and changes after issuing.',
    'sections' => [
        [
            'id' => 'change',
            'heading' => 'Changing it',
            'intro' => 'A bill is never edited.',
            'items' => [
                [
                    'label' => 'Fine',
                    'text' => 'With nothing paid, the voucher is reissued with it at once; otherwise it goes on the next one.',
                ],
                [
                    'label' => 'Concession',
                    'text' => 'The same, taken off.',
                ],
                [
                    'label' => 'Reissue',
                    'text' => 'Issues it again with the current fees.',
                ],
                [
                    'label' => 'Cancel',
                    'text' => 'Only while nothing is paid on it.',
                ],
            ],
        ],
    ],
];
