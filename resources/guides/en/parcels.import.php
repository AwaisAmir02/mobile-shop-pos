<?php

// Guide: Upload Parcels. Labels match the screen exactly.

return [
    'title' => 'Upload Parcels',
    'summary' => 'Book a shipper\'s whole file at once.',
    'sections' => [
        [
            'id' => 'upload',
            'heading' => 'Uploading',
            'items' => [
                [
                    'label' => 'Download Template',
                    'text' => 'The columns the file needs. A shipper\'s own export usually works too if its headings are similar.',
                ],
                [
                    'label' => 'Book Parcels',
                    'text' => 'Books every row that is right. Rows with a problem are listed with the reason and left out.',
                ],
                [
                    'label' => 'Order number',
                    'text' => 'Rows whose order number is already booked for that shipper in the last 30 days are skipped, so a corrected file can be sent again.',
                ],
            ],
        ],
    ],
];
