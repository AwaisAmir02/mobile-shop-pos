<?php

// Guide: Donors. Labels match the screen exactly.

return [
    'title' => 'Donors',
    'summary' => 'Who may give blood: their group, last donation and any deferral.',
    'sections' => [
        [
            'id' => 'donors',
            'heading' => 'Donors',
            'items' => [
                [
                    'label' => 'Register a donor',
                    'text' => 'Name, CNIC, sex and date of birth. The CNIC is kept encrypted.',
                ],
                [
                    'label' => 'Take donation',
                    'text' => 'Shown when the donor can give today.',
                ],
                [
                    'label' => 'Defer',
                    'text' => 'Stops the donor giving until a date, or for good, with the reason.',
                ],
            ],
        ],
    ],
];
