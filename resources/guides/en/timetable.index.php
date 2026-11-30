<?php

// Guide: Timetable. Labels match the screen exactly.

return [
    'title' => 'Timetable',
    'summary' => 'Each section\'s week, period by period, and who teaches when.',
    'sections' => [
        [
            'id' => 'week',
            'heading' => 'The week',
            'intro' => 'Pick a subject in each cell; its teacher comes from Classes → Subjects.',
            'items' => [
                [
                    'label' => 'Bell times',
                    'text' => 'The school\'s periods and breaks, with separate Friday times if you want.',
                ],
                [
                    'label' => 'By teacher',
                    'text' => 'One teacher\'s periods for the week.',
                ],
                [
                    'label' => 'Clashes',
                    'text' => 'A teacher can\'t be in two sections, or a section and a batch, at the same time: that cell is refused, and any clash is listed at the top.',
                ],
            ],
        ],
    ],
];
