<?php

// Guide (Roman Urdu): Retainers. Labels match the screen exactly.

return [
    'title' => 'Retainers',
    'summary' => 'Client ko har mahine ek muqarrar raqam ka bill, khud ba khud.',
    'sections' => [
        [
            'id' => 'retainers',
            'heading' => 'Retainers',
            'items' => [
                [
                    'label' => 'New Retainer',
                    'text' => 'Client, kis cheez ka, mahana raqam aur bill ka din. Har mahine usi din invoice sales tax ke saath banti hai, baghair payment.',
                ],
                [
                    'label' => 'Bill now',
                    'text' => 'Jo mahina abhi due hai use foran bill karta hai, rozana run ka intezar kiye baghair.',
                ],
                [
                    'label' => 'Bill again',
                    'text' => 'Kisi mahine ki invoice cancel hone ke baad us mahine ko dobara bill karta hai. Cancel shuda mahina khud dobara bill nahin hota.',
                ],
                [
                    'label' => 'Pause',
                    'text' => 'Resume karne tak billing rok deta hai. End hamesha ke liye band karta hai.',
                ],
            ],
        ],
    ],
];
