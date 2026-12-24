<?php

// Guide: Tiffin Plans (home kitchen) / Standing Orders (bakery). Labels match the screen exactly.

return [
    'title' => 'Tiffin Plans & Standing Orders',
    'summary' => 'Customer ko muqarrar dinon par ek jaisi delivery, jis ka bill khud har din, hafte ya mahine banta hai.',
    'sections' => [
        [
            'id' => 'day',
            'heading' => 'Deliveries',
            'intro' => 'Ek din ek waqt: kis ko kya jayega, aur kul kya banana hai. Jo din skip na ho woh deliver mana jata hai.',
            'items' => [
                [
                    'label' => 'To make',
                    'text' => 'Us din jane wali har line jama, skip chhod kar: kitchen ya bakery ki list.',
                ],
                [
                    'label' => 'Skip',
                    'text' => 'Us din kuch nahin jata. Deliver wapas laga deta hai.',
                ],
                [
                    'label' => 'Skip days…',
                    'text' => 'Kai din ki chhutti, jaise shehar se bahar. Jo din delivery ke bill par aa chuke hon woh skip nahin hote.',
                ],
            ],
        ],
        [
            'id' => 'plans',
            'heading' => 'Plans',
            'items' => [
                [
                    'label' => 'New plan',
                    'text' => 'Customer, delivery ke din aur kya jayega. Line menu ya products ki cheez ho sakti hai, ya apne alfaaz jaise "Lunch, chef\'s choice". Line ko din dein to woh sirf us din jati hai.',
                ],
                [
                    'label' => 'Priced',
                    'text' => 'Jo deliver ho us ka: har muddat khatam hone ke agle din, deliver hue dinon ka bill. Fixed price: muddat shuru hote hi bill, adhoori muddat ka hissa, aur skip se farq nahin padta.',
                ],
                [
                    'label' => 'Bill now',
                    'text' => 'Raat ke run ka intezar kiye baghair sab se purani due muddat ka bill abhi banata hai. Har bill customer ke khaate mein unpaid jata hai.',
                ],
                [
                    'label' => 'Bill again',
                    'text' => 'Muddat ka bill cancel hone ke baad dobara banata hai. Cancel bill khud dobara nahin banta.',
                ],
                [
                    'label' => 'End',
                    'text' => 'Aaj ke baad band. Jo muddat deliver ho chuki us ka bill phir bhi banta hai.',
                ],
            ],
        ],
    ],
];
