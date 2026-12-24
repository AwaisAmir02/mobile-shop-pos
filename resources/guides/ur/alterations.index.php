<?php

// Guide (Roman Urdu): Alterations. Labels stay in English, exactly as on screen.

return [
    'title' => 'Alterations',
    'summary' => 'Alteration ke liye aaye kapre: kya karna hai, kitne paise, aur kab tak dena hai. '
        .'Kaam ho jaye to customer ko WhatsApp par batayein; jab woh le jaye to charge baqi sales ki tarah bill hota hai.',
    'sections' => [
        [
            'id' => 'take-in',
            'heading' => 'Alteration lena',
            'steps' => [
                'Take in an Alteration dabayein.',
                'Customer chunein, ya naye customer ka naam aur mobile likhein (mobile ready message ke liye hai).',
                'Kya alter karna hai, charge, aur agar waada kiya hai to pickup ki tareekh likhein.',
                'Take in dabayein. Yeh In the workshop & ready mein dikhega, sab se pehle wala pickup upar.',
            ],
        ],
        [
            'id' => 'ready',
            'heading' => 'Kaam ho jane par',
            'items' => [
                ['label' => 'Ready', 'text' => 'Ise pickup ke liye tayyar likh deta hai.'],
                ['label' => 'WhatsApp', 'text' => 'Aap ke phone par WhatsApp kholta hai, message ke saath ke kapra tayyar hai aur kitne paise hain.'],
                ['label' => 'Late', 'text' => 'Laal rang mein, jab pickup ki tareekh guzar gayi ho aur kaam abhi tayyar na ho.'],
            ],
        ],
        [
            'id' => 'collect',
            'heading' => 'Customer ka le jana',
            'steps' => [
                'Collect dabayein aur payment ka tareeqa chunein: cash, card ya wallet account, ya On their account.',
                'Collect & bill dabayein. Ek line par charge ke saath sale ban jati hai; On their account se yeh un ke dues mein rehta hai.',
                'Baad mein woh sale cancel karein to alteration dobara ready ho jati hai, naye sire se collect karne ke liye.',
            ],
        ],
    ],
];
