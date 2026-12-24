<?php

// Guide (Roman Urdu): Book Parcel. Labels match the screen exactly.

return [
    'title' => 'Book Parcel',
    'summary' => 'Ek parcel, likhte likhte qeemat ke saath.',
    'sections' => [
        [
            'id' => 'book',
            'heading' => 'Booking',
            'items' => [
                [
                    'label' => 'Shipper',
                    'text' => 'Account wala shipper. Us ka charge baad mein, delivery ya wapsi par, us ki terms ke mutabiq lagta hai.',
                ],
                [
                    'label' => 'Walk-in: no account, pays now',
                    'text' => 'Counter par charge le kar receipt banti hai. Walk-in COD nahin bhej sakta kyun ke paise dene ke liye account nahin.',
                ],
                [
                    'label' => 'COD to collect (Rs)',
                    'text' => 'Woh cash jo rider receiver se shipper ke liye leta hai. Order pehle se paid ho to khali chorein.',
                ],
                [
                    'label' => 'Ask the receiver for a code at the door (sent to their phone)',
                    'text' => 'Shipper ki terms se tick hota hai; is parcel ke liye badal sakte hain. Code WhatsApp par jata hai, ya SMS se jahan woh on ho. Code ke baghair rider delivered nahin likh sakta.',
                ],
                [
                    'label' => 'Risky receiver',
                    'text' => 'Isi phone ya address par pehle parcel wapas aaye, ya darwaze par inkaar hua, kisi bhi shipper ke. Bhejne se pehle call karein. Shipper yeh nahin dekhte.',
                ],
                [
                    'label' => 'Charge',
                    'text' => 'Shipper ke rate card se: zone, wazan ya size, fuel aur COD fee.',
                ],
            ],
        ],
    ],
];
