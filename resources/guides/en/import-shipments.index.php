<?php

// Guide: Shipments. Labels match the screen exactly.

return [
    'title' => 'Shipments',
    'summary' => 'Your imports on their way, from the LC to clearance, and what landing each one cost.',
    'sections' => [
        [
            'id' => 'list',
            'heading' => 'The list',
            'items' => [
                [
                    'label' => 'On the way',
                    'text' => 'Shipments not yet cleared. Cleared ones move to the other tab.',
                ],
                [
                    'label' => 'Where it is',
                    'text' => 'The last step reached, from its dates: LC opened, in transit, arrived, cleared.',
                ],
                [
                    'label' => 'Import charges',
                    'text' => 'Duty, clearing, freight and the like paid on it, spread into the cost of what it brought in.',
                ],
                [
                    'label' => 'Purchase Orders',
                    'text' => 'A shipment is added from its purchase order, with Add Shipment.',
                ],
            ],
        ],
    ],
];
