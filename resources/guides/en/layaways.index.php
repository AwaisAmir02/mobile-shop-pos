<?php

// Guide: Layaway (the list and each layaway's page). Labels match the screens exactly.

return [
    'title' => 'Layaway',
    'summary' => 'Put items aside for a customer against a deposit. They stay in your stock but the register won\'t sell them to anyone else '
        .'until the customer picks them up, or you let them go.',
    'sections' => [
        [
            'id' => 'put-aside',
            'heading' => 'Putting items aside',
            'steps' => [
                'Tap Put Items Aside and choose the customer, or type a new one.',
                'Search for each item by name or barcode and tap it. Change the quantity, or the price if you agreed another.',
                'Set Hold until (30 days unless you change it), and the deposit taken now and how it was paid.',
                'Tap Put aside. Only stock that is free can be put aside: not already held for an order or another layaway.',
            ],
        ],
        [
            'id' => 'pickup',
            'heading' => 'Deposits and pickup',
            'items' => [
                ['label' => 'Receive deposit', 'text' => 'Another payment towards it. Deposits stay the customer\'s money until the pickup bill uses them.'],
                ['label' => 'Pick up & bill', 'text' => 'Makes the sale at the prices agreed. The deposits pay their part; the rest is paid now or left On their account.'],
                ['label' => 'Let it go', 'text' => 'The items go back on sale. The deposit is Refunded (in cash or to an account) or Kept by the shop.'],
            ],
        ],
    ],
];
