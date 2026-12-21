<?php

// Guide: COD Cash. Labels match the screen exactly.

return [
    'title' => 'COD Cash',
    'summary' => 'Cash collected for shippers: from riders, and out to shippers.',
    'sections' => [
        [
            'id' => 'riders',
            'heading' => 'With riders',
            'items' => [
                [
                    'label' => 'Cash to hand in',
                    'text' => 'What the rider collected on parcels they delivered and has not brought in yet.',
                ],
                [
                    'label' => 'Take Cash',
                    'text' => 'Count it and type what you counted. Untick a parcel if its cash is not there yet.',
                ],
                [
                    'label' => 'Owes from before',
                    'text' => 'A shortage is kept against the rider, not the shipper. Press Repaid when they pay it back. The owner can press Write Off to forgive it, and it counts as an expense.',
                ],
                [
                    'label' => 'They Paid Us',
                    'text' => 'For parcels Leopards or PostEx delivered for you. Tick the ones on their statement and type what reached you. What they kept is saved as an expense. In a network it goes to the branch chosen in Courier Setup, head office unless you change it.',
                ],
            ],
        ],
        [
            'id' => 'branches',
            'heading' => 'Branch cash (courier networks)',
            'items' => [
                [
                    'label' => 'Send to Head Office',
                    'text' => 'A branch sends the COD riders handed in there, and any other cash with it. Shippers can be paid from it only after head office counts it in.',
                ],
                [
                    'label' => 'Count In',
                    'text' => 'Head office types what arrived. If it is short, the difference stays on the branch\'s cash until someone explains it.',
                ],
                [
                    'label' => 'Franchise branches',
                    'text' => 'A franchise can\'t keep COD as cash. When its rider hands in, the money goes straight into one of head office\'s accounts.',
                ],
            ],
        ],
        [
            'id' => 'shippers',
            'heading' => 'Owed to shippers',
            'items' => [
                [
                    'label' => 'Ready to pay',
                    'text' => 'COD the riders have handed in. Cash still with a rider cannot be paid out.',
                ],
                [
                    'label' => 'Pay Shipper',
                    'text' => 'Tick the parcels, see what comes off and what they get, then press Record Payout after sending the money.',
                ],
                [
                    'label' => 'Your charges',
                    'text' => 'Come off the COD unless this shipper is billed monthly. Change that on their page under Shippers.',
                ],
                [
                    'label' => 'Tax withheld',
                    'text' => 'Only if you switched it on under Courier Setup. It is worked out on the full COD of each parcel, before your charges.',
                ],
            ],
        ],
        [
            'id' => 'handed-in',
            'heading' => 'Handed in',
            'items' => [
                [
                    'label' => 'Cancel',
                    'text' => 'A deposit saved by mistake goes back to the rider, with any shortage on it. Not possible once a shipper was paid from it.',
                ],
            ],
        ],
        [
            'id' => 'paid',
            'heading' => 'Paid out',
            'items' => [
                [
                    'label' => 'Print Statement',
                    'text' => 'A PDF for the shipper with every parcel, the tax withheld, your charges and what they got.',
                ],
                [
                    'label' => 'Download CSV',
                    'text' => 'Every parcel on the payout, one per line. Over 500 parcels, the PDF adds them up by day and this file has each one.',
                ],
                [
                    'label' => 'Cancel Payout',
                    'text' => 'Use it if the transfer failed. The parcels wait to be paid again and the bill for your charges is cancelled.',
                ],
                [
                    'label' => 'Paid to Tax Department',
                    'text' => 'Record the withheld tax after you have paid it over. Nothing is sent to FBR from here.',
                ],
            ],
        ],
    ],
];
