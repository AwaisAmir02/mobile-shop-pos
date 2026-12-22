<?php

// Guide (Roman Urdu): Work Orders. Labels match the screen exactly.

return [
    'title' => 'Work Orders',
    'summary' => 'Kai din mein banne wala maal, ghar par ya job worker se; jab tak tayyar na ho, is ka material work in progress mein rehta hai.',
    'sections' => [
        [
            'id' => 'orders',
            'heading' => 'Work orders',
            'items' => [
                [
                    'label' => 'New Work Order',
                    'text' => 'Bill of materials wali product ki ek miqdaar plan karta hai. Jab tak order par material issue na karein, stock se kuch nahin nikalta.',
                ],
                [
                    'label' => 'Made by',
                    'text' => 'In-house, ya aap ke vendors mein se job worker (silai, rangai waghaira). Job worker ka charge purchase ki tarah un ka banta hai aur Vendors par ada hota hai.',
                ],
                [
                    'label' => 'Show',
                    'text' => 'Open orders plan ya kaam mein hain; baqi mukammal ya cancel ho chuke.',
                ],
                [
                    'label' => 'Plan Production',
                    'text' => 'Ek miqdaar banane mein lagne wala har hissa aur material, har level tak, nikalta hai aur orders plan karta hai. Tab dikhta hai jab aap ke plan mein parts planning aur schedule ho.',
                ],
                [
                    'label' => 'Calendar',
                    'text' => 'Mahine ke open orders un dinon par jin par plan hain, ya jis din due hain. Surkh wale late hain. Tareekhein aap rakhte hain; khud ba khud kuch schedule nahin hota.',
                ],
                [
                    'label' => 'Materials',
                    'text' => 'Ready tab jab order ko jo kuch abhi chahiye woh stock mein ho. Stock pehle sab se zaroori aur jaldi wale orders ke liye ginta hai, is liye ek hi material wale do orders dono ready nahin dikhte.',
                ],
            ],
        ],
    ],
];
