<?php

// Guide (Roman Urdu): Printers. Labels match the screen exactly.

return [
    'title' => 'Printers',
    'summary' => 'Print agent ke zariye tickets aur bills seedhe thermal printers par.',
    'sections' => [
        [
            'id' => 'printers',
            'heading' => 'Setup',
            'intro' => 'Browser se print hamesha chalta rehta hai.',
            'items' => [
                [
                    'label' => 'Add agent',
                    'text' => 'Aap ke computer par print agent ke liye token banata hai, sirf ek dafa dikhta hai.',
                ],
                [
                    'label' => 'Add Printer',
                    'text' => 'Network printer IP se, ya Windows mein laga printer naam se, aur kis station ke liye.',
                ],
                [
                    'label' => 'Test',
                    'text' => 'Test page print karta hai.',
                ],
                [
                    'label' => 'Retry',
                    'text' => 'Nakaam print dobara bhejta hai.',
                ],
            ],
        ],
    ],
];
