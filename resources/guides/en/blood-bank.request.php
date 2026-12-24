<?php

// Guide: Blood request. Labels match the screen exactly.

return [
    'title' => 'Blood request',
    'summary' => 'Group the patient, cross-match, issue and watch the transfusion.',
    'sections' => [
        [
            'id' => 'issue',
            'heading' => 'Issuing',
            'items' => [
                [
                    'label' => 'Cross-match',
                    'text' => 'Red cells need a compatible cross-match before they go out; a compatible unit is kept for this patient.',
                ],
                [
                    'label' => 'Issue',
                    'text' => 'Records who took the unit and prints the issue slip. In an emergency a doctor can release red cells before the cross-match; that is written on the slip.',
                ],
                [
                    'label' => 'Came back',
                    'text' => 'A unit returned unused within 30 minutes goes back on the shelf; later, it is thrown away. Its charge is cancelled.',
                ],
                [
                    'label' => 'Reaction',
                    'text' => 'Report a transfusion reaction: its kind, how bad, and what was done. It can\'t be edited afterwards.',
                ],
            ],
        ],
    ],
];
