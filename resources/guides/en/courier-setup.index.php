<?php

// Guide: Courier Setup. Labels match the screen exactly.

return [
    'title' => 'Courier Setup',
    'summary' => 'Where you deliver, who delivers there, and what you charge.',
    'sections' => [
        [
            'id' => 'areas',
            'heading' => 'Zones & cities',
            'items' => [
                [
                    'label' => 'Add Zone',
                    'text' => 'A zone is a price area, like Within city or Other cities. Your rate cards charge by zone.',
                ],
                [
                    'label' => 'Add Cities',
                    'text' => 'One city or area per line. Choose the zone it belongs to and who delivers there.',
                ],
                [
                    'label' => 'Who delivers there',
                    'text' => 'Our own riders, or a city you forward to Leopards or PostEx because your riders do not go there.',
                ],
                [
                    'label' => 'Remove',
                    'text' => 'A zone can be removed once no city is in it.',
                ],
            ],
        ],
        [
            'id' => 'rates',
            'heading' => 'Rate cards',
            'items' => [
                [
                    'label' => 'Add Rate Card',
                    'text' => 'Prices per zone: up to 0.5 kg, up to 1 kg, and each extra kg or part of one. A change applies to parcels booked after it.',
                ],
                [
                    'label' => 'Returned parcel %',
                    'text' => 'What you charge when a parcel comes back, as a percent of its delivery charge and fuel. It replaces them: a returned parcel is not charged both.',
                ],
                [
                    'label' => 'Default card',
                    'text' => 'Used for walk-ins and every shipper without their own card. Give a shipper their own on their page under Shippers.',
                ],
            ],
        ],
        [
            'id' => 'settings',
            'heading' => 'Settings',
            'items' => [
                [
                    'label' => 'Tracking numbers start with',
                    'text' => 'The letters before each tracking number. The rest is drawn at random, so nobody can guess another parcel.',
                ],
                [
                    'label' => 'Size to weight divisor',
                    'text' => 'For big, light boxes: length x width x height in cm, divided by this, is the kg charged when it is more than the scale weight.',
                ],
                [
                    'label' => 'Tax on COD',
                    'text' => 'Off unless you switch it on and enter your own rate. It comes off every payout, on the full COD of each parcel. Ask your tax adviser which rate applies.',
                ],
                [
                    'label' => 'COD from Leopards & PostEx',
                    'text' => 'For a network: the branch they pay, head office unless you change it. Taken as cash at another branch, it has to be sent to head office before shippers are paid from it. A franchise can not be chosen.',
                ],
                [
                    'label' => 'WhatsApp messages',
                    'text' => 'Choose what the receiver and the shipper are told when a parcel moves. None is on until you tick it, since Meta may charge for each message.',
                ],
            ],
        ],
    ],
];
