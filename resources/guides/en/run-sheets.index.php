<?php

// Guide: Run Sheets. Labels match the screen exactly.

return [
    'title' => 'Run Sheets',
    'summary' => 'Give parcels to a rider, and see who is out.',
    'sections' => [
        [
            'id' => 'give',
            'heading' => 'Giving parcels out',
            'items' => [
                [
                    'label' => 'Scan a parcel',
                    'text' => 'Scan each label, or tick parcels in the list. Pick a city to see only its parcels.',
                ],
                [
                    'label' => 'Hand Over',
                    'text' => 'Choose the rider and press it. The parcels are on their phone straight away. Given more later the same day, they join the same sheet.',
                ],
                [
                    'label' => 'Going back to shipper',
                    'text' => 'Parcels being returned are in the list too, so the same rider can drop them off.',
                ],
            ],
        ],
        [
            'id' => 'sheet',
            'heading' => 'One sheet',
            'items' => [
                [
                    'label' => 'Delivered',
                    'text' => 'For a rider without a phone: type who took it. The history says the office recorded it.',
                ],
                [
                    'label' => 'Not Delivered',
                    'text' => 'Choose why. The parcel counts one failed try.',
                ],
                [
                    'label' => 'Not Tried',
                    'text' => 'The rider brought it back without trying. It is at the office again.',
                ],
                [
                    'label' => 'Close Sheet',
                    'text' => 'When every parcel has an answer. Those not delivered go back to the office, ready for the next run.',
                ],
                [
                    'label' => 'Print Sheet',
                    'text' => 'Every stop with the cash to collect and room for a signature.',
                ],
            ],
        ],
    ],
];
