<?php

// Guide (Roman Urdu): Parcels. Labels match the screen exactly.

return [
    'title' => 'Parcels',
    'summary' => 'Aap ke tamam parcels, aur har ek kahan hai.',
    'sections' => [
        [
            'id' => 'list',
            'heading' => 'List',
            'items' => [
                [
                    'label' => 'Scan in at the office',
                    'text' => 'Parcel office pohanchne par tracking number scan ya type karke Receive dabayein.',
                ],
                [
                    'label' => 'Print Labels',
                    'text' => 'Parcels par tick karke labels print karein, 4 x 6 inch stickers par ya A4 par chaar. Ek waqt mein 200 tak.',
                ],
                [
                    'label' => 'Number, receiver, phone or order no.',
                    'text' => 'Search har parcel mein dekhti hai, status koi bhi ho.',
                ],
            ],
        ],
        [
            'id' => 'one',
            'heading' => 'Ek parcel',
            'items' => [
                [
                    'label' => 'Edit',
                    'text' => 'Jab tak rider na le jaye, details theek ho sakti hain aur charge dobara lagta hai. Us ke baad nahin badalta.',
                ],
                [
                    'label' => 'Cancel Parcel',
                    'text' => 'Sirf bahar jane se pehle. Walk-in ki payment bhi cancel hoti hai, is liye paise wapas karein.',
                ],
                [
                    'label' => 'Lost or Damaged',
                    'text' => 'Parcel baghair charge aur COD ke band ho jata hai. Shipper ko jo dein woh expense hai.',
                ],
                [
                    'label' => 'Collected Here',
                    'text' => 'Receiver khud office se lene aya. Cash lein, likhein kis ne liya, aur cash kahan gaya.',
                ],
                [
                    'label' => 'Risky',
                    'text' => 'Is receiver ke phone ya address par pehle parcel wapas aaye ya inkaar hua, kisi bhi shipper ke. Tafseel ke liye us par mouse rakhein. Sirf woh parcel jo abhi niklay nahin.',
                ],
                [
                    'label' => 'Reverse',
                    'text' => 'Buyer ki wapsi jo shipper ko ja rahi hai, Pickups se book hui. Yeh kabhi kisi ko risky receiver nahin banati.',
                ],
            ],
        ],
    ],
];
