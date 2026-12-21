<?php

// Guide (Roman Urdu): Riders. Labels match the screen exactly.

return [
    'title' => 'Riders',
    'summary' => 'Aap ke parcels kaun le jata hai, aur kaise sign in karta hai.',
    'sections' => [
        [
            'id' => 'add',
            'heading' => 'Rider add karna',
            'items' => [
                [
                    'label' => 'Add Rider',
                    'text' => 'Koi naya, ya jo pehle se staff mein hai. Aap khud deliver karte hain to apne aap ko bhi add karein.',
                ],
                [
                    'label' => 'Signing in',
                    'text' => 'Un ka apna login sirf un ke parcels kholta hai aur plan ke staff users mein nahin gina jata. Ya jo login pehle se hai woh, ya koi nahin.',
                ],
                [
                    'label' => 'Working for you now',
                    'text' => 'Chorne par tick hata dein. Login band ho jata hai, history rehti hai.',
                ],
            ],
        ],
        [
            'id' => 'phone',
            'heading' => 'Rider ke phone par',
            'items' => [
                [
                    'label' => 'To deliver',
                    'text' => 'Har parcel ka address, phone, map aur lene wala cash.',
                ],
                [
                    'label' => 'Delivered',
                    'text' => 'Jis ne liya us ka naam likhte hain aur photo lete hain. Shipper code mangta ho to receiver parh kar batata hai.',
                ],
                [
                    'label' => 'Not Delivered',
                    'text' => 'Wajah chunte hain. Try Again se usi din dobara list mein aa jata hai.',
                ],
                [
                    'label' => 'No connection',
                    'text' => 'Kaam page par ruka rehta hai aur net aate hi khud chala jata hai. Page khula rakhna hai.',
                ],
            ],
        ],
    ],
];
