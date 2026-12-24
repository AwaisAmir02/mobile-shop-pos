<?php

// Guide: Food Setup. Labels match the screen exactly.

return [
    'title' => 'Food Setup',
    'summary' => 'Your bill settings, kitchen stations, tables and staff.',
    'sections' => [
        [
            'id' => 'bill',
            'heading' => 'Bill settings',
            'intro' => 'These apply to bills made from now on.',
            'items' => [
                [
                    'label' => 'Add sales tax to bills',
                    'text' => 'Your own cash and card / wallet rates, added on top or already in your prices. Nothing is sent to a tax authority unless you connect one in Settings › Integrations › Tax authorities.',
                ],
                [
                    'label' => 'Service charge %',
                    'text' => 'Only on the order types you tick, usually dine-in.',
                ],
                [
                    'label' => 'Take tips on bills (paid to whoever took the order, on their payslip)',
                    'text' => 'Off: the bill has no tip box.',
                ],
            ],
        ],
        [
            'id' => 'setup',
            'heading' => 'Stations, tables and staff',
            'items' => [
                [
                    'label' => 'Add Station',
                    'text' => 'Grill, Tandoor, Drinks: each ticket prints per station.',
                ],
                [
                    'label' => 'Add Table',
                    'text' => 'Only when you seat customers.',
                ],
                [
                    'label' => 'Add',
                    'text' => 'Waiters, cooks and riders, so orders, tips and deliveries can be put on them.',
                ],
            ],
        ],
    ],
];
