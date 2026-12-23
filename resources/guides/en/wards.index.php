<?php

// Guide: Beds. Labels match the screen exactly.

return [
    'title' => 'Beds',
    'summary' => 'Every ward, room and bed, and who is in it.',
    'sections' => [
        [
            'id' => 'admit',
            'heading' => 'Admitting',
            'items' => [
                ['label' => 'Admit patient', 'text' => 'Pick a free bed, the attending doctor and the reason.'],
                ['label' => 'Advance deposit', 'text' => 'Taken now and taken off the final bill at discharge.'],
            ],
        ],
    ],
];
