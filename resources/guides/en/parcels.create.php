<?php

// Guide: Book Parcel. Labels match the screen exactly.

return [
    'title' => 'Book Parcel',
    'summary' => 'One parcel, priced as you type.',
    'sections' => [
        [
            'id' => 'book',
            'heading' => 'Booking',
            'items' => [
                [
                    'label' => 'Shipper',
                    'text' => 'A shipper with an account. Their charge comes later, when the parcel is delivered or returned, the way their terms say.',
                ],
                [
                    'label' => 'Walk-in: no account, pays now',
                    'text' => 'Takes the charge at the counter and makes a receipt. A walk-in cannot send COD, because there is no account to pay it to.',
                ],
                [
                    'label' => 'COD to collect (Rs)',
                    'text' => 'The cash the rider takes from the receiver for the shipper. Leave it blank if the order is already paid.',
                ],
                [
                    'label' => 'Ask the receiver for a code at the door (sent to their phone)',
                    'text' => 'Ticked from the shipper\'s terms; change it for this parcel. The code goes on WhatsApp, or by SMS where that is switched on. The rider can\'t mark it delivered without it.',
                ],
                [
                    'label' => 'Risky receiver',
                    'text' => 'Earlier parcels to the same phone or address came back, or were refused at the door, for any of your shippers. Call before it goes out. Shippers never see this.',
                ],
                [
                    'label' => 'Charge',
                    'text' => 'From the shipper\'s rate card: zone, weight or size, fuel and COD fee.',
                ],
            ],
        ],
    ],
];
