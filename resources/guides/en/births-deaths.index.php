<?php

// Guide: Births & deaths. Labels match the screen exactly.

return [
    'title' => 'Births & deaths',
    'summary' => 'The hospital\'s birth and death registers, with their printouts.',
    'sections' => [
        [
            'id' => 'registers',
            'heading' => 'Registers',
            'items' => [
                [
                    'label' => 'Birth slip',
                    'text' => 'For the family to register the birth at the union council or NADRA.',
                ],
                [
                    'label' => 'Certificate',
                    'text' => 'The death certificate, for registration and cancelling the CNIC.',
                ],
                [
                    'label' => 'Open',
                    'text' => 'Fill in or correct a line. A change to what was written needs a reason, and the earlier value is kept.',
                ],
            ],
        ],
    ],
];
