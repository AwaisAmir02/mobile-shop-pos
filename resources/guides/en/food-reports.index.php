<?php

// Guide: Food Reports. Labels match the screen exactly.

return [
    'title' => 'Food Reports',
    'summary' => 'What sold and what it cost, tax and tips on the bills, ingredients and voids.',
    'sections' => [
        [
            'id' => 'reports',
            'heading' => 'Reading it',
            'items' => [
                [
                    'label' => 'Food cost',
                    'text' => 'Menu items\' recipe cost against what they sold for, with anything recipes wanted that stock didn\'t hold.',
                ],
                [
                    'label' => 'Sales tax on bills',
                    'text' => 'At your own rates, as a total to check your own return against. Not filed anywhere.',
                ],
                [
                    'label' => 'Tips by staff',
                    'text' => 'What each person is owed, paid on their payslip.',
                ],
                [
                    'label' => 'Kitchen voids',
                    'text' => 'Items taken off after the kitchen had them, and why.',
                ],
            ],
        ],
    ],
];
