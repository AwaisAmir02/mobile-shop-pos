<?php

// Guide (Roman Urdu): Stock Transfers. Labels match the screen exactly.

return [
    'title' => 'Stock Transfers',
    'summary' => 'Ek branch se doosri branch ko bheja gaya stock. Har branch sirf apna stock bechti hai, is liye stock ko zaroorat wali jagah le jane ka tareeqa transfer hai.',
    'sections' => [
        [
            'id' => 'how',
            'heading' => 'Transfer kaise kaam karta hai',
            'steps' => [
                'New Transfer banayein: kis branch se nikal raha hai aur kis branch ko ja raha hai chunein, phir products aur quantity dalein. Sirf woh add hota hai jo bhejne wali branch ke paas hai.',
                'Send karein. Stock usi waqt bhejne wali branch se nikal jata hai, sab se purana pehle, bilkul sale ki tarah. Raste mein yeh kisi branch par nahin bik sakta.',
                'Delivery note print kar ke maal ke saath bhejein, taa ke doosri branch check kar sake.',
                'Lene wali branch transfer khol kar Receive dabaye. Stock apni asal stock date aur expiry ke saath unke stock mein shamil hota hai, is liye usi tarteeb se bikta hai.',
            ],
        ],
        [
            'id' => 'list',
            'heading' => 'List',
            'intro' => 'Is mein woh transfers hain jo aap ki branch se gaye ya aaye, ya All branches par sab.',
            'items' => [
                ['label' => 'New Transfer', 'text' => 'Naya transfer shuru karein. Foran bhej sakte hain ya draft save kar sakte hain.'],
                ['label' => 'Draft', 'text' => 'Save hai magar bheja nahin: kuch nahin hila, abhi badla ja sakta hai.'],
                ['label' => 'On its way', 'text' => 'Bhej diya, abhi receive nahin hua.'],
                ['label' => 'Received', 'text' => 'Pohanch gaya. Received transfer cancel nahin hota: stock wapas lana ho to naye transfer par wapas bhejein.'],
            ],
        ],
        [
            'id' => 'money',
            'heading' => 'Qeemat aur hisaab',
            'intro' => 'Transfer se shop ke stock ki qeemat nahin badalti, sirf jagah badalti hai. Har cheez apne stock ki cost par jati hai. Raste mein hisaab mein yeh Stock in transit hai; jo kam pohanche woh write-off hota hai.',
        ],
    ],
];
