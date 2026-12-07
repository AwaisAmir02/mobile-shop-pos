<?php

// Guide (Roman Urdu): New Transfer (and changing a draft). Labels match the screen exactly.

return [
    'title' => 'New Transfer',
    'summary' => 'Kya bhejna hai, kis branch se kis branch ko. Sirf woh stock add hota hai jo bhejne wali branch ke paas hai.',
    'sections' => [
        [
            'id' => 'items',
            'heading' => 'Banana',
            'items' => [
                ['label' => 'Find product', 'text' => 'Naam ya barcode se dhoondein. Sirf woh products nazar aate hain jo bhejne wali branch ke paas hain, kitne hain yeh bhi.'],
                ['label' => 'From', 'text' => 'Jis branch se stock nikalta hai. Ek branch wala staff hamesha apni branch se bhejta hai.'],
                ['label' => 'To', 'text' => 'Jo branch receive karegi.'],
                ['label' => 'Send Now', 'text' => 'Save aur foran send: stock abhi bhejne wali branch se nikal jata hai.'],
                ['label' => 'Save as Draft', 'text' => 'Kuch hilaye baghair save, baad mein bhejne ke liye.'],
            ],
        ],
    ],
];
