<?php

// Guide (Roman Urdu): Hubs & Bags. Labels match the screen exactly.

return [
    'title' => 'Hubs & Bags',
    'summary' => 'Apni branches ke darmiyan parcels bhejein, har haath badalne par scan ke saath.',
    'sections' => [
        [
            'id' => 'arrivals',
            'heading' => 'Arrivals',
            'items' => [
                [
                    'label' => 'Scan In',
                    'text' => 'Bag ya parcel jab aap ki branch pohanche to scan karein. Bag ka ek scan us ke andar ki har cheez ke liye kafi hai. Bohat se numbers ek saath bhi paste ho sakte hain.',
                ],
                [
                    'label' => 'On the way here',
                    'text' => 'Jo trips aap ki branch ke liye nikal chuki hain aur abhi poori scan nahin huin.',
                ],
                [
                    'label' => 'Bags to open',
                    'text' => 'Aap ki branch ke bags jo aa chuke hain. Khol kar parcels scan karke nikalein.',
                ],
                [
                    'label' => 'Waiting to go on',
                    'text' => 'Aap ki branch mein parcels jo doosri branch deliver karti hai, aur wapas jane wale.',
                ],
            ],
        ],
        [
            'id' => 'bags',
            'heading' => 'Bags',
            'items' => [
                [
                    'label' => 'Start Bag',
                    'text' => 'Chunein kahan ja raha hai, phir har parcel scan karke dalein.',
                ],
                [
                    'label' => 'Seal Bag',
                    'text' => 'Is ke baad band safar karta hai. Print Tag se us ka barcode milta hai.',
                ],
                [
                    'label' => 'Unseal',
                    'text' => 'Sirf nikalne se pehle, parcel dalne ya nikalne ke liye.',
                ],
                [
                    'label' => 'Open Bag',
                    'text' => 'Doosri taraf pohanch kar. Har parcel scan karke nikalein; Finish dabayein to jo scan nahin hua woh missing ho jata hai.',
                ],
            ],
        ],
        [
            'id' => 'trips',
            'heading' => 'Trips',
            'items' => [
                [
                    'label' => 'Send Trip',
                    'text' => 'Sealed bags par tick karein, khule parcels scan karein, branch chunein aur bhej dein. Print Manifest driver ke liye list deta hai.',
                ],
                [
                    'label' => 'Close Trip',
                    'text' => 'Doosri taraf, jab gari khali ho jaye. Jo scan nahin hua woh missing ho jata hai. Sab scan ho jaye to trip khud band ho jati hai.',
                ],
                [
                    'label' => 'Cancel Trip',
                    'text' => 'Agar gari nikli hi nahin. Sab cheezein wapas apni jagah.',
                ],
            ],
        ],
        [
            'id' => 'missing',
            'heading' => 'Missing',
            'items' => [
                [
                    'label' => 'Found it',
                    'text' => 'Jis branch ke paas ho wahin scan kar lein. Phir missing nahin rehta.',
                ],
                [
                    'label' => 'Won\'t turn up',
                    'text' => 'Bag ya parcel khol kar lost mark karein. Shipper se charge nahin hota.',
                ],
            ],
        ],
    ],
];
