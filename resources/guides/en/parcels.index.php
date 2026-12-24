<?php

// Guide: Parcels. Labels match the screen exactly.

return [
    'title' => 'Parcels',
    'summary' => 'Every parcel you carry, and where it is.',
    'sections' => [
        [
            'id' => 'list',
            'heading' => 'The list',
            'items' => [
                [
                    'label' => 'Scan in at the office',
                    'text' => 'Scan or type a tracking number and press Receive when a parcel reaches your office.',
                ],
                [
                    'label' => 'Print Labels',
                    'text' => 'Tick parcels and print their labels, on 4 x 6 inch stickers or four to an A4 page. Up to 200 at a time.',
                ],
                [
                    'label' => 'Number, receiver, phone or order no.',
                    'text' => 'A search looks through every parcel, whatever its status.',
                ],
            ],
        ],
        [
            'id' => 'one',
            'heading' => 'One parcel',
            'items' => [
                [
                    'label' => 'Edit',
                    'text' => 'Until a rider takes it out you can correct its details, and the charge is worked out again. After that it is fixed.',
                ],
                [
                    'label' => 'Cancel Parcel',
                    'text' => 'Only before it goes out. A walk-in\'s payment is cancelled with it, so give the money back.',
                ],
                [
                    'label' => 'Lost or Damaged',
                    'text' => 'Closes the parcel with no charge and no COD. Anything you pay the shipper for it is an expense.',
                ],
                [
                    'label' => 'Collected Here',
                    'text' => 'The receiver came to your office for it. Take the cash, type who took it, and choose where the cash goes.',
                ],
                [
                    'label' => 'Risky',
                    'text' => 'Earlier parcels to this receiver\'s phone or address came back or were refused at the door, for any of your shippers. Hover for the details. Only parcels still to go out are flagged.',
                ],
                [
                    'label' => 'Reverse',
                    'text' => 'A buyer\'s return going back to the shipper, booked from Pickups. It never counts against anyone as a risky receiver.',
                ],
            ],
        ],
    ],
];
