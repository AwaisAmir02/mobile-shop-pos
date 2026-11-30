<?php

// Guide (Roman Urdu): Platform Orders. Labels match the screen exactly.

return [
    'title' => 'Platform Orders',
    'summary' => 'Delivery app ke orders kitchen mein, pickup par bill.',
    'sections' => [
        [
            'id' => 'orders',
            'heading' => 'Orders',
            'items' => [
                [
                    'label' => 'Match',
                    'text' => 'Platform ki item ko aap ke menu item se milata hai; agle orders khud mil jate hain.',
                ],
                [
                    'label' => 'Accept to kitchen',
                    'text' => 'Foran kitchen bhejta hai. Baqi waqt dekhte rahein.',
                ],
                [
                    'label' => 'Picked up',
                    'text' => 'Us platform ki sale ke taur par bill banata hai.',
                ],
                [
                    'label' => 'Connect',
                    'text' => 'Delivery app ke liye connection (Channel API). Apni website Settings › Online Store se connect karein.',
                ],
            ],
        ],
    ],
];
