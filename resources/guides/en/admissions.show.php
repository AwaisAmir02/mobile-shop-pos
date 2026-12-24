<?php

// Guide: Admission. Labels match the screen exactly.

return [
    'title' => 'Admission',
    'summary' => 'One stay in hospital: its bed, charges, advance and discharge.',
    'sections' => [
        [
            'id' => 'bill',
            'heading' => 'Running bill',
            'items' => [
                ['label' => 'Add charge', 'text' => 'A service from your menu or any amount, on the admission.'],
                ['label' => 'More advance', 'text' => 'Takes another deposit.'],
                ['label' => 'Move bed', 'text' => 'Moves the patient. Each stay is charged at its own rate.'],
            ],
        ],
        [
            'id' => 'discharge',
            'heading' => 'Discharge',
            'items' => [
                ['label' => 'Discharge', 'text' => 'Adds the room days, takes the advance off and leaves the rest owed on the payer\'s account.'],
                ['label' => 'Sign', 'text' => 'Signs the discharge summary, ready to print.'],
            ],
        ],
        [
            'id' => 'chart',
            'heading' => 'On the ward',
            'tool' => 'inpatient_charts',
            'needs' => 'health-clinical',
            'items' => [
                ['label' => 'Chart', 'text' => 'The medicine orders and doses given, the vitals and the notes for this stay.'],
            ],
        ],
    ],
];
