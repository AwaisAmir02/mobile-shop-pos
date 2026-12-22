<?php

// Guide: Purchase Suggestions. Labels match the screen exactly.

return [
    'title' => 'Purchase Suggestions',
    'summary' => 'What to buy next and from whom: products running low, and what booked orders, catering events and work orders still need, less what is already on order.',
    'sections' => [
        [
            'id' => 'list',
            'heading' => 'What is on the list',
            'items' => [
                [
                    'label' => 'Reorder level',
                    'text' => 'A product shows when its stock, with what is still coming on purchase orders, falls to this level. Not set, it uses 5. Set 0 to see it only when an order needs it.',
                ],
                [
                    'label' => 'Needed for',
                    'text' => 'Booked sales orders, confirmed catering events (their menu for the guest count) and work orders (materials for the units not issued yet). "Short for these orders" means even stock plus what is on order will not cover them.',
                ],
                [
                    'label' => 'Suggested',
                    'text' => 'Enough to cover those orders and bring stock back to twice the reorder level, at the last price you paid. Products you make yourself from a recipe are never listed.',
                ],
                [
                    'label' => 'Top up to',
                    'text' => 'With warehouse management, what a suggestion fills the stock up to, instead of twice the reorder level.',
                ],
            ],
        ],
        [
            'id' => 'order',
            'heading' => 'Ordering',
            'items' => [
                [
                    'label' => 'Order all from',
                    'text' => 'Opens a new purchase order for that vendor with every product in the group. Check the quantities and costs, then save. Once saved, they count as on order and leave the list.',
                ],
                [
                    'label' => 'Set level',
                    'text' => 'The product\'s reorder level and usual vendor. Without a usual vendor, it is grouped under whoever it was last bought from. You can also set both on the product.',
                ],
            ],
        ],
    ],
];
