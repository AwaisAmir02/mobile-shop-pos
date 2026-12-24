<?php

// Guide: Blood requests. Labels match the screen exactly.

return [
    'title' => 'Blood requests',
    'summary' => 'A doctor\'s request for blood for a patient, open ones first.',
    'sections' => [
        [
            'id' => 'requests',
            'heading' => 'Requests',
            'items' => [
                [
                    'label' => 'New request',
                    'text' => 'Choose the patient, the component, how many units and how urgent. It links itself to their admission or their ER visit.',
                ],
            ],
        ],
    ],
];
