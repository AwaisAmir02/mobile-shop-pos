<?php

// Guide (Roman Urdu): Food Setup. Labels match the screen exactly.

return [
    'title' => 'Food Setup',
    'summary' => 'Bill ki settings, kitchen stations, tables aur staff.',
    'sections' => [
        [
            'id' => 'bill',
            'heading' => 'Bill ki settings',
            'intro' => 'Yeh ab se bannay wale bills par lagti hain.',
            'items' => [
                [
                    'label' => 'Add sales tax to bills',
                    'text' => 'Aap ki apni cash aur card / wallet rates, upar se ya qeemat ke andar. Jab tak aap Settings › Integrations › Tax authorities mein connect na karein, kisi tax idare ko kuch nahin bheja jata.',
                ],
                [
                    'label' => 'Service charge %',
                    'text' => 'Sirf un orders par jin par aap tick karein, aam taur par dine-in.',
                ],
                [
                    'label' => 'Take tips on bills (paid to whoever took the order, on their payslip)',
                    'text' => 'Band ho to bill par tip ka khana nahin hota.',
                ],
            ],
        ],
        [
            'id' => 'setup',
            'heading' => 'Stations, tables aur staff',
            'items' => [
                [
                    'label' => 'Add Station',
                    'text' => 'Grill, Tandoor, Drinks: har ticket station ke hisaab se print hota hai.',
                ],
                [
                    'label' => 'Add Table',
                    'text' => 'Sirf agar aap customers ko bithate hain.',
                ],
                [
                    'label' => 'Add',
                    'text' => 'Waiters, cooks aur riders, taa ke orders, tips aur deliveries un par daali ja sakein.',
                ],
            ],
        ],
    ],
];
