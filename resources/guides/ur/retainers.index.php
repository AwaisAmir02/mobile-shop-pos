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
                    'label' => 'Hours included',
                    'text' => 'Fee mein mahine ke kitne ghante shamil hain. Timesheets mein is retainer par likhe ghante is mein se ginte hain. Ghante ahem na hon to khali chhor dein.',
                ],
                [
                    'label' => 'Carry over up to',
                    'text' => 'Bache hue ghante mahina khatam hone par khatam ho jate hain, jab tak aap yahan figure na likhein. Phir utne ghante tak sirf agle mahine mein jate hain, aur sirf us mahine se jis ka bill bana ho.',
                ],
                [
                    'label' => 'Charge or not',
                    'text' => 'Tab dikhta hai jab guzra hua mahina apne ghanton se barh jaye. Sab, kuch ya koi bhi nahin approve karein. Jo approve ho woh agli invoice par jata hai; is ke baghair kuch charge nahin hota. Is ke baad woh ghante badal nahin sakte, jab tak invoice se pehle Undo na dabayein.',
                ],
                [
                    'label' => 'Bill extra hours',
                    'text' => 'Approve shuda extra ghante alag invoice par, jab retainer khatam ho, ruka ho, ya us ki koi aur invoice na aani ho.',
                ],
                [
                    'label' => 'Pause',
                    'text' => 'Resume karne tak billing rok deta hai. End hamesha ke liye band karta hai.',
                ],
            ],
        ],
    ],
];
