<?php

// Guide (Roman Urdu): one Stock Transfer. Labels match the screen exactly.

return [
    'title' => 'Stock Transfer',
    'summary' => 'Ek transfer: is par kya hai, kis batch se aaya, aur aage kya karna hai.',
    'sections' => [
        [
            'id' => 'actions',
            'heading' => 'Aap kya kar sakte hain',
            'items' => [
                ['label' => 'Send', 'text' => 'Sirf draft. Stock bhejne wali branch se nikalta hai, purana pehle. Is ke baad receive hone tak kisi branch par nahin bik sakta.'],
                ['label' => 'Change', 'text' => 'Sirf draft: branches, products ya quantity badlein.'],
                ['label' => 'Receive', 'text' => 'Lene wali branch ke liye. Jo asal mein pohancha woh likhein. Yeh apni asal stock date aur expiry ke saath unke stock mein shamil hota hai. Kuch kam ho to batayein kya hua: kami write-off hoti hai.'],
                ['label' => 'Delivery note', 'text' => 'Maal ke saath bhejne wala note, kaun sa maal kis batch se, aur dono taraf sign ki jagah.'],
                ['label' => 'Cancel transfer', 'text' => 'Receive hone se pehle. Bheje gaye transfer ka stock unhi batches mein wapas jata hai jahan se nikla. Receive ke baad cancel nahin: stock naye transfer par wapas bhejein.'],
            ],
        ],
    ],
];
