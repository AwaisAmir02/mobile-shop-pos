<?php

// Guide (Roman Urdu): Stock Counts. Labels match the screen exactly.

return [
    'title' => 'Stock Counts',
    'summary' => 'Shelf par jo hai woh ginna, aur records ko us ke mutabiq karna.',
    'sections' => [
        [
            'id' => 'start',
            'heading' => 'Count shuru karna',
            'items' => [
                [
                    'label' => 'Everything here',
                    'text' => 'Har product jo branch ke paas hai ya kisi bin mein hai, har bin ki ek line aur ek No bin ki.',
                ],
                [
                    'label' => 'Chosen products',
                    'text' => 'Sirf woh jo aap jorein.',
                ],
                [
                    'label' => 'Blind count',
                    'text' => 'Ginne wale records ke figures nahi dekhte, sirf ginne wali lines.',
                ],
            ],
        ],
    ],
];
