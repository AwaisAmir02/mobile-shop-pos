<?php

// Guide (Roman Urdu): Timetable. Labels match the screen exactly.

return [
    'title' => 'Timetable',
    'summary' => 'Har section ka hafta, period ba period, aur kaun kab parhata hai.',
    'sections' => [
        [
            'id' => 'week',
            'heading' => 'The week',
            'intro' => 'Har khane mein subject chunein; us ka teacher Classes → Subjects se aata hai.',
            'items' => [
                [
                    'label' => 'Bell times',
                    'text' => 'School ke periods aur break, chahein to Friday ke alag time.',
                ],
                [
                    'label' => 'By teacher',
                    'text' => 'Aik teacher ke hafte ke periods.',
                ],
                [
                    'label' => 'Clashes',
                    'text' => 'Aik teacher aik waqt mein do sections, ya section aur batch, mein nahin ho sakta: woh khana qubool nahin hota, aur har clash upar likha aata hai.',
                ],
            ],
        ],
    ],
];
