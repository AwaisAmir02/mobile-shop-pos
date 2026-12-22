<?php

// Guide: Work Centres. Labels match the screen exactly.

return [
    'title' => 'Work Centres',
    'summary' => 'Your machines and lines, shared by capacity and maintenance: the hours each runs, its days, the people it needs, and days it is shut.',
    'sections' => [
        [
            'id' => 'register',
            'heading' => 'The register',
            'items' => [
                [
                    'label' => 'Code',
                    'text' => 'A short name, like CNC-1, used on routings and the board.',
                ],
                [
                    'label' => 'Hours a day',
                    'text' => 'The hours it runs on a working day. With fewer people on it than it needs, it gets that share of these hours.',
                ],
                [
                    'label' => 'Days it works',
                    'text' => 'The weekdays it runs. Other days show as shut.',
                ],
                [
                    'label' => 'People needed to run it',
                    'text' => 'How many people it takes to run at full hours.',
                ],
                [
                    'label' => 'Who runs it',
                    'text' => 'With staff attendance, the people who work it: each day\'s attendance sets how many are on it. Days ahead count everyone named.',
                ],
                [
                    'label' => 'People usually on it',
                    'text' => 'Without attendance, or with no one named, how many are usually on it. Blank means the people it needs.',
                ],
                [
                    'label' => 'Archive',
                    'text' => 'Takes it off the register. A centre a routing, a maintenance schedule or an open maintenance job uses can\'t be archived; change those first.',
                ],
            ],
        ],
        [
            'id' => 'shut',
            'heading' => 'Shut days',
            'items' => [
                [
                    'label' => 'Shut days',
                    'text' => 'A holiday for the whole factory, or a day one machine is down. The board shows it as shut and plans nothing there.',
                ],
            ],
        ],
    ],
];
