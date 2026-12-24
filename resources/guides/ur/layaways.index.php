<?php

// Guide (Roman Urdu): Layaway (list aur har layaway ka page). Labels stay in English, exactly as on screen.

return [
    'title' => 'Layaway',
    'summary' => 'Customer ke liye cheezein deposit le kar alag rakhein. Yeh aap ke stock mein rehti hain magar register inhein kisi aur ko nahin bechta '
        .'jab tak customer le na jaye, ya aap inhein chhor na dein.',
    'sections' => [
        [
            'id' => 'put-aside',
            'heading' => 'Cheezein alag rakhna',
            'steps' => [
                'Put Items Aside dabayein aur customer chunein, ya naya likhein.',
                'Har cheez naam ya barcode se dhoondein aur us par tap karein. Quantity badlein, ya qeemat agar koi aur tay hui hai.',
                'Hold until (badlein nahin to 30 din), aur abhi liya gaya deposit aur us ka tareeqa likhein.',
                'Put aside dabayein. Sirf woh stock alag rakha ja sakta hai jo farigh ho: kisi order ya doosre layaway ke liye pehle se rakha na ho.',
            ],
        ],
        [
            'id' => 'pickup',
            'heading' => 'Deposit aur pickup',
            'items' => [
                ['label' => 'Receive deposit', 'text' => 'Is ke liye ek aur payment. Deposit pickup ke bill tak customer ka paisa rehta hai.'],
                ['label' => 'Pick up & bill', 'text' => 'Tay shuda qeematon par sale banata hai. Deposit apna hissa ada karte hain; baqi abhi diya jaye ya On their account rahe.'],
                ['label' => 'Let it go', 'text' => 'Cheezein dobara bikne ke liye aa jati hain. Deposit Refunded (cash ya account mein) hota hai ya Kept by the shop.'],
            ],
        ],
    ],
];
