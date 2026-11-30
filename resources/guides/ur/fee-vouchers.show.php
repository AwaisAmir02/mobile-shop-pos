<?php

// Guide (Roman Urdu): Fee Voucher. Labels match the screen exactly.

return [
    'title' => 'Fee Voucher',
    'summary' => 'Ek voucher: har bachay ki fees, kya ada hua, aur banne ke baad tabdeeli.',
    'sections' => [
        [
            'id' => 'change',
            'heading' => 'Tabdeeli',
            'intro' => 'Bill kabhi edit nahin hota.',
            'items' => [
                [
                    'label' => 'Fine',
                    'text' => 'Kuch ada na hua ho to voucher foran dobara banta hai; warna agle par lagta hai.',
                ],
                [
                    'label' => 'Concession',
                    'text' => 'Isi tarah, kam ho kar.',
                ],
                [
                    'label' => 'Reissue',
                    'text' => 'Mojooda fees ke saath dobara banata hai.',
                ],
                [
                    'label' => 'Cancel',
                    'text' => 'Sirf jab tak is par kuch ada na hua ho.',
                ],
            ],
        ],
    ],
];
