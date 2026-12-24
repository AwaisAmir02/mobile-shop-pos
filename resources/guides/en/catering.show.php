<?php

// Guide: Catering Event. Labels match the screen exactly.

return [
    'title' => 'Catering Event',
    'summary' => 'Quote it with options per head, confirm it with a deposit, and bill it on the final headcount.',
    'sections' => [
        [
            'id' => 'quote',
            'heading' => 'Quoting',
            'items' => [
                [
                    'label' => 'Add Option',
                    'text' => 'A menu with its price per head, its dishes (from the menu for their recipes) and fixed extras like a tent.',
                ],
                [
                    'label' => 'Quote PDF',
                    'text' => 'The quote with every option, to print or send.',
                ],
                [
                    'label' => 'Send on WhatsApp',
                    'text' => 'Opens WhatsApp with the quote typed out, from your own phone.',
                ],
            ],
        ],
        [
            'id' => 'confirm',
            'heading' => 'Confirming',
            'items' => [
                [
                    'label' => 'Confirm',
                    'text' => 'The option chosen, the guests the customer guarantees (the bill is never for fewer) and the deposit.',
                ],
                [
                    'label' => 'Add deposit',
                    'text' => 'More advance before the event.',
                ],
            ],
        ],
        [
            'id' => 'bill',
            'heading' => 'Billing',
            'intro' => 'Bill once, after the event, on the final headcount. The deposits pay first; the rest now, on instalments or on account. The dishes\' ingredients come off stock then, never stopping the bill.',
            'items' => [
                [
                    'label' => 'Bill the event',
                    'text' => 'Shows the total with your tax and service charge before it is made.',
                ],
                [
                    'label' => 'Cancel event',
                    'text' => 'Within your cutoff before a confirmed event the deposit is kept; earlier it stays the customer\'s.',
                ],
            ],
        ],
        [
            'id' => 'crew',
            'heading' => 'Running the event',
            'intro' => 'Who works it, what goes along and when, all printed on the event sheet for the team.',
            'items' => [
                [
                    'label' => 'Staff',
                    'text' => 'Your staff or people hired for the day, their role and when they arrive. Costs are for planning only: pay them through Payroll.',
                ],
                [
                    'label' => 'Equipment',
                    'text' => 'Your own or rented, from whom and at what cost. Tick each item once it is back. Record rentals under Expenses.',
                ],
                [
                    'label' => 'Timings',
                    'text' => 'The day in order: loading, leaving, setting up, serving.',
                ],
                [
                    'label' => 'Event sheet',
                    'text' => 'A PDF for the kitchen and the floor: the menu, prep list, staff, equipment and timings. No prices.',
                ],
            ],
        ],
    ],
];
