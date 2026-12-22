<?php

// Guide: My Shift. Labels match the screen exactly.

return [
    'title' => 'My Shift',
    'summary' => 'Your own cash drawer for one shift: open it with the float you start with, and count it when you hand over. '
        .'The app works out what should be there from the cash you took and paid out while it was open.',
    'sections' => [
        [
            'id' => 'open',
            'heading' => 'Starting a shift',
            'steps' => [
                'Count the cash in the drawer before your first sale.',
                'Choose the cash you are counting (the branch cash, or a drawer of its own if the shop has one) and type the float.',
                'Tap Open shift. From now on, every cash sale, payment and refund you record into it counts towards this shift.',
            ],
        ],
        [
            'id' => 'during',
            'heading' => 'While it is open',
            'items' => [
                ['label' => 'Came in', 'text' => 'Cash you took into this drawer since the shift opened: sales, udhaar payments, counter services.'],
                ['label' => 'Went out', 'text' => 'Cash you paid out of it: refunds, expenses, vendor payments.'],
                ['label' => 'Should be there', 'text' => 'The float, plus what came in, less what went out. Only your own entries count, not another cashier\'s.'],
            ],
        ],
        [
            'id' => 'close',
            'heading' => 'Closing',
            'steps' => [
                'Count the cash in the drawer.',
                'Type it in Cash counted and tap Close shift.',
                'A shortage or extra is shown, and Cash & Balances is corrected by it, as a Count does.',
            ],
        ],
        [
            'id' => 'history',
            'heading' => 'Your last shifts',
            'items' => [
                ['label' => 'Expected', 'text' => 'What should have been in the drawer when it closed.'],
                ['label' => 'Counted', 'text' => 'What was counted.'],
                ['label' => 'Difference', 'text' => 'Short, over, or matched. The owner sees every cashier\'s shifts in Cash & Balances › Shifts.'],
            ],
        ],
    ],
];
