<?php

// Guide: Students. Labels match the screen exactly.

return [
    'title' => 'Students',
    'summary' => 'Who is studying, in which class, and their family. A family is the parent who pays and gets the messages; brothers and sisters share one.',
    'sections' => [
        [
            'id' => 'admit',
            'heading' => 'Admitting',
            'intro' => 'Admit Student adds a child with their family.',
            'items' => [
                [
                    'label' => 'New family',
                    'text' => 'The parent\'s name and mobile. A mobile already on file joins that family.',
                ],
                [
                    'label' => 'Brother or sister already here',
                    'text' => 'Find the family by name or mobile.',
                ],
                [
                    'label' => 'Concession %',
                    'text' => 'Off fees that allow it, such as tuition.',
                ],
                [
                    'label' => 'Own amounts for this student',
                    'text' => 'Replaces the class amount; 0 means not charged.',
                ],
                [
                    'label' => 'Put on the family\'s next voucher',
                    'text' => 'One-off fees such as admission.',
                ],
            ],
        ],
        [
            'id' => 'leave',
            'heading' => 'Leaving',
            'intro' => 'A student who left keeps their fee record.',
            'items' => [
                [
                    'label' => 'Left',
                    'text' => 'No more vouchers or attendance; their photo is deleted.',
                ],
                [
                    'label' => 'Erase details',
                    'text' => 'Clears their name, date of birth and attendance for good. Bills stay.',
                ],
                [
                    'label' => 'Promote',
                    'text' => 'Moves everyone in one section to another.',
                ],
            ],
        ],
    ],
];
