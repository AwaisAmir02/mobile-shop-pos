<?php

// Guide: Chart. Labels match the screen exactly.

return [
    'title' => 'Chart',
    'summary' => 'One admission\'s medicines, vitals and notes, written as they happen.',
    'sections' => [
        [
            'id' => 'medicines',
            'heading' => 'Medicines',
            'items' => [
                [
                    'label' => 'New order',
                    'text' => 'The doctor\'s order: medicine, dose, route, how often and for how many days. Name the doctor who ordered it.',
                ],
                [
                    'label' => 'Due',
                    'text' => 'A dose falling due now. Tap it at the bedside to mark it given, held, refused or missed.',
                ],
                [
                    'label' => 'Overdue',
                    'text' => 'Due more than an hour ago and not marked yet.',
                ],
                [
                    'label' => 'Stop',
                    'text' => 'Ends an order. To change a dose or the times, stop it and write a new one.',
                ],
                [
                    'label' => 'Give a dose',
                    'text' => 'For a when-needed (SOS) order: records a dose whenever it is given.',
                ],
            ],
        ],
        [
            'id' => 'vitals',
            'heading' => 'Vitals',
            'items' => [
                [
                    'label' => 'Add vitals',
                    'text' => 'BP, pulse, temperature, breathing, oxygen, sugar and pain, at the time taken.',
                ],
                [
                    'label' => 'ICU readings',
                    'text' => 'GCS, breathing support, FiO2, PEEP, CVP and fluids in and out, with the day\'s fluid balance. Always on in an ICU ward.',
                ],
            ],
        ],
        [
            'id' => 'notes',
            'heading' => 'Notes',
            'items' => [
                [
                    'label' => 'Add note',
                    'text' => 'A doctor\'s progress note or a nursing note, dated. Kept encrypted.',
                ],
                [
                    'label' => 'Strike out',
                    'text' => 'An entry made in error stays on the chart, crossed out, with your reason. Enter the right one again.',
                ],
            ],
        ],
        [
            'id' => 'registers',
            'heading' => 'Registers',
            'items' => [
                [
                    'label' => 'Request blood',
                    'text' => 'Opens a blood request for this patient, tied to this admission.',
                    'tool' => 'blood_bank',
                ],
                [
                    'label' => 'Raise MLC',
                    'text' => 'Puts the case on the medico-legal register for the police.',
                    'tool' => 'emergency',
                ],
                [
                    'label' => 'Record a birth',
                    'text' => 'One line per baby on the birth register, with a birth slip to print.',
                    'tool' => 'births_deaths',
                ],
                [
                    'label' => 'Record the death',
                    'text' => 'Puts the death on the register, with the certificate to print.',
                    'tool' => 'births_deaths',
                ],
            ],
        ],
    ],
];
