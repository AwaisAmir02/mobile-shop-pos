<?php

// Guide (Roman Urdu): Shipper Invoices. Labels match the screen exactly.

return [
    'title' => 'Shipper Invoices',
    'summary' => 'Un shippers ko bill karein jo COD se katwane ke bajaye mahine par dete hain.',
    'sections' => [
        [
            'id' => 'bill',
            'heading' => 'Jin ka bill nahi bana',
            'items' => [
                [
                    'label' => 'Parcels finished up to',
                    'text' => 'Pichle mahine ke aakhir se shuru hota hai. Sirf us tareekh tak deliver ya wapas hue parcels ginay jate hain.',
                ],
                [
                    'label' => 'Make Invoice',
                    'text' => 'In sab charges ka ek bill banta hai, jo baqi bills ki tarah wajib hota hai. Payment bill par ya Receivables mein lein.',
                ],
                [
                    'label' => 'Invoice All Monthly Shippers',
                    'text' => 'Har Billed monthly shipper ka ek invoice bana deta hai.',
                ],
            ],
        ],
        [
            'id' => 'made',
            'heading' => 'Invoices',
            'items' => [
                [
                    'label' => 'Parcel List',
                    'text' => 'PDF jis mein invoice ka har parcel hai, saath bhejne ke liye.',
                ],
                [
                    'label' => 'CSV',
                    'text' => 'Wohi list Excel ke liye. 500 se zyada parcels hon to PDF din ke hisab se jorta hai aur har parcel is file mein hota hai.',
                ],
                [
                    'label' => 'Cancelling one',
                    'text' => 'Invoice khol kar wahin cancel karein. Us ke parcels dobara bill hone ka intezar karte hain.',
                ],
            ],
        ],
    ],
];
