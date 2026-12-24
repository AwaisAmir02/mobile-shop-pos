<?php

// Guide: Donations. Labels match the screen exactly.

return [
    'title' => 'Donations',
    'summary' => 'Take a donation, then group and screen it before its units go on the shelf.',
    'sections' => [
        [
            'id' => 'donations',
            'heading' => 'Donations',
            'items' => [
                [
                    'label' => 'Take a donation',
                    'text' => 'The checks first (weight, Hb, BP, pulse). A donor who isn\'t fit, or gave too recently, is stopped.',
                ],
                [
                    'label' => 'Group',
                    'text' => 'ABO and Rh(D) of the bag. It must match the donor\'s recorded group.',
                ],
                [
                    'label' => 'Screen',
                    'text' => 'Hepatitis B and C, HIV, syphilis and malaria. Any reactive result throws away the bag\'s units and defers the donor for good.',
                ],
            ],
        ],
    ],
];
