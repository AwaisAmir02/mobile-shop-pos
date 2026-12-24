<?php

// Guide (Roman Urdu): Dispensary. Labels match the screen exactly.

return [
    'title' => 'Dispensary',
    'summary' => 'Sign shuda nuskhe apne stock se dein, pehle khatam hone wali expiry pehle.',
    'sections' => [
        [
            'id' => 'give',
            'heading' => 'Dawa dena',
            'items' => [
                ['label' => 'Switch Stock on', 'text' => 'Dispensary aapka stock istemal karti hai: ek dafa on karein.'],
                ['label' => 'Give out', 'text' => 'Har miqdar chunein. Admit mareez ki dawaiyan running bill par jaati hain.'],
                [
                    'label' => 'Send to ward',
                    'text' => 'Ward orders mein: admit mareez ke medicine chart ke liye stock, taqreeban ek din ki khuraak, unke running bill par.',
                    'tool' => 'inpatient_charts',
                ],
            ],
        ],
    ],
];
