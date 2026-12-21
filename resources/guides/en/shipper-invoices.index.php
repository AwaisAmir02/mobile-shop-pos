<?php

// Guide: Shipper Invoices. Labels match the screen exactly.

return [
    'title' => 'Shipper Invoices',
    'summary' => 'Bill shippers who pay by the month instead of out of their COD.',
    'sections' => [
        [
            'id' => 'bill',
            'heading' => 'Not billed yet',
            'items' => [
                [
                    'label' => 'Parcels finished up to',
                    'text' => 'Starts at the end of last month. Only parcels delivered or returned by then are counted.',
                ],
                [
                    'label' => 'Make Invoice',
                    'text' => 'One bill with all of those charges, owed like any other bill. Take the payment on the bill itself or under Receivables.',
                ],
                [
                    'label' => 'Invoice All Monthly Shippers',
                    'text' => 'Makes one invoice for each shipper set to Billed monthly.',
                ],
            ],
        ],
        [
            'id' => 'made',
            'heading' => 'Invoices',
            'items' => [
                [
                    'label' => 'Parcel List',
                    'text' => 'A PDF with every parcel on the invoice, to send with it.',
                ],
                [
                    'label' => 'CSV',
                    'text' => 'The same list as a file for Excel. Over 500 parcels, the PDF adds them up by day and this file has each one.',
                ],
                [
                    'label' => 'Cancelling one',
                    'text' => 'Open the invoice and cancel it there. Its parcels wait to be billed again.',
                ],
            ],
        ],
    ],
];
