<?php

// Guide: Floor Plan. Labels match the screen exactly.

return [
    'title' => 'Floor Plan',
    'summary' => 'Drag each table to where it stands. Food Orders shows the same plan with who is sitting where.',
    'sections' => [
        [
            'id' => 'arrange',
            'heading' => 'Arranging the floor',
            'intro' => 'Each area (Hall, Family, Roof) has its own plan.',
            'items' => [
                [
                    'label' => 'Put a table on the plan',
                    'text' => 'Places it in a free spot. Then drag it into place, or select it and use the arrow keys.',
                ],
                [
                    'label' => 'Take off',
                    'text' => 'Takes the table off the plan. It still shows on Food Orders, below the plan.',
                ],
            ],
        ],
    ],
];
