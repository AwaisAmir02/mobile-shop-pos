<?php

// Guide (Roman Urdu): Courier Setup. Labels match the screen exactly.

return [
    'title' => 'Courier Setup',
    'summary' => 'Aap kahan deliver karte hain, wahan kaun deliver karta hai, aur kitna charge hota hai.',
    'sections' => [
        [
            'id' => 'areas',
            'heading' => 'Zones aur cities',
            'items' => [
                [
                    'label' => 'Add Zone',
                    'text' => 'Zone ek price area hai, jaise Within city ya Other cities. Rate card zone ke hisab se charge karta hai.',
                ],
                [
                    'label' => 'Add Cities',
                    'text' => 'Har line mein ek city ya area. Uska zone aur wahan deliver karne wala chunein.',
                ],
                [
                    'label' => 'Who delivers there',
                    'text' => 'Apne riders, ya woh city jo aap Leopards ya PostEx ko forward karte hain kyun ke aap ke riders wahan nahin jate.',
                ],
                [
                    'label' => 'Remove',
                    'text' => 'Zone tab hatta hai jab us mein koi city na ho.',
                ],
            ],
        ],
        [
            'id' => 'rates',
            'heading' => 'Rate cards',
            'items' => [
                [
                    'label' => 'Add Rate Card',
                    'text' => 'Har zone ki qeemat: 0.5 kg tak, 1 kg tak, aur har extra kg ya us ka hissa. Tabdeeli sirf baad mein book hone wale parcels par lagti hai.',
                ],
                [
                    'label' => 'Returned parcel %',
                    'text' => 'Parcel wapas aane par kitna charge, delivery charge aur fuel ka percent. Ye un ki jagah lagta hai, dono nahin lagte.',
                ],
                [
                    'label' => 'Default card',
                    'text' => 'Walk-ins aur un shippers ke liye jin ka apna card nahin. Shipper ko apna card us ke page par Shippers mein dein.',
                ],
            ],
        ],
        [
            'id' => 'settings',
            'heading' => 'Settings',
            'items' => [
                [
                    'label' => 'Tracking numbers start with',
                    'text' => 'Har tracking number se pehle ke letters. Baqi number random hota hai, taake koi doosra parcel guess na kar sake.',
                ],
                [
                    'label' => 'Size to weight divisor',
                    'text' => 'Baray magar halkay dabbon ke liye: length x width x height cm mein, is se taqseem karke jo kg aaye, agar tol se zyada ho to wahi charge hota hai.',
                ],
                [
                    'label' => 'Tax on COD',
                    'text' => 'Off rehta hai jab tak aap on kar ke apna rate na likhein. Har payout se, har parcel ke poore COD par katta hai. Apne tax adviser se rate poochein.',
                ],
                [
                    'label' => 'COD from Leopards & PostEx',
                    'text' => 'Network ke liye: woh kis branch ko paisa dete hain, warna head office ko. Kisi aur branch mein cash liya to shippers ko dene se pehle usay head office bhejna hoga. Franchise nahin chuni ja sakti.',
                ],
                [
                    'label' => 'WhatsApp messages',
                    'text' => 'Chunein ke parcel hilne par receiver aur shipper ko kya bataya jaye. Tick karne tak koi message nahi jata, kyunke Meta har message ka charge le sakta hai.',
                ],
            ],
        ],
    ],
];
