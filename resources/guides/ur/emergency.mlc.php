<?php

// Guide (Roman Urdu): MLC register. Labels match the screen exactly.

return [
    'title' => 'MLC register',
    'summary' => 'Police ke liye medico-legal cases, mahine ke hisaab se.',
    'sections' => [
        [
            'id' => 'cases',
            'heading' => 'Cases',
            'items' => [
                [
                    'label' => 'Open',
                    'text' => 'Police station, officer aur docket number aane par bharein. Likha hua badalne ke liye wajah chahiye, aur pehli value mehfooz rehti hai.',
                ],
                [
                    'label' => 'Not yet told',
                    'text' => 'Police ko abhi bataya nahin gaya.',
                ],
                [
                    'label' => 'Print',
                    'text' => 'Police ke liye MLC report, zakhmon ki tafseel ke saath jaise likhi gayi.',
                ],
            ],
        ],
    ],
];
