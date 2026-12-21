<?php

// Guide: Hubs & Bags. Labels match the screen exactly.

return [
    'title' => 'Hubs & Bags',
    'summary' => 'Move parcels between your branches, with a scan at every handover.',
    'sections' => [
        [
            'id' => 'arrivals',
            'heading' => 'Arrivals',
            'items' => [
                [
                    'label' => 'Scan In',
                    'text' => 'Scan a bag or a parcel when it reaches your branch. One scan of a bag stands for everything in it. You can paste many numbers at once.',
                ],
                [
                    'label' => 'On the way here',
                    'text' => 'Trips that have left for your branch and aren\'t all scanned in yet.',
                ],
                [
                    'label' => 'Bags to open',
                    'text' => 'Bags for your branch that have arrived. Open one and scan its parcels out.',
                ],
                [
                    'label' => 'Waiting to go on',
                    'text' => 'Parcels at your branch that another branch delivers, and returns going home.',
                ],
            ],
        ],
        [
            'id' => 'bags',
            'heading' => 'Bags',
            'items' => [
                [
                    'label' => 'Start Bag',
                    'text' => 'Choose where it is going, then scan each parcel in.',
                ],
                [
                    'label' => 'Seal Bag',
                    'text' => 'After this it travels closed. Print Tag gives it a barcode to scan.',
                ],
                [
                    'label' => 'Unseal',
                    'text' => 'Only before it leaves, to add or take out a parcel.',
                ],
                [
                    'label' => 'Open Bag',
                    'text' => 'At the other end. Scan each parcel out; press Finish and whatever you didn\'t scan is marked as missing.',
                ],
            ],
        ],
        [
            'id' => 'trips',
            'heading' => 'Trips',
            'items' => [
                [
                    'label' => 'Send Trip',
                    'text' => 'Tick the sealed bags, scan any loose parcels, choose the branch and send. Print Manifest gives the driver the list.',
                ],
                [
                    'label' => 'Close Trip',
                    'text' => 'At the other end, when the vehicle is empty. Anything not scanned in becomes missing. If everything is scanned, the trip closes by itself.',
                ],
                [
                    'label' => 'Cancel Trip',
                    'text' => 'If the vehicle never left. Everything goes back to where it was.',
                ],
            ],
        ],
        [
            'id' => 'missing',
            'heading' => 'Missing',
            'items' => [
                [
                    'label' => 'Found it',
                    'text' => 'Just scan it in at whichever branch has it. It stops being missing.',
                ],
                [
                    'label' => 'Won\'t turn up',
                    'text' => 'Open the bag or parcel and mark it as lost. The shipper isn\'t charged for it.',
                ],
            ],
        ],
    ],
];
