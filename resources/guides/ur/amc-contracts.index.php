<?php

// Guide (Roman Urdu): Maintenance Contracts. Labels match the screen exactly.

return [
    'title' => 'Maintenance Contracts',
    'summary' => 'Saalana maintenance contract (AMC): customer pehle paise deta hai aur muddat tak us ke unit ke visits cover hote hain.',
    'sections' => [
        [
            'id' => 'list',
            'heading' => 'Contracts',
            'intro' => 'Customer, unit, serial ya AMC number se dhoondein.',
            'items' => [
                ['label' => 'Running', 'text' => 'Bill ho chuke contracts jo abhi khatam nahin hue.'],
                ['label' => 'Ending in 30 days', 'text' => 'Woh contracts jin par renewal ki baat karni hai.'],
                ['label' => 'Not billed', 'text' => 'Bane hue magar bill nahin hue. Bill hone tak kuch cover nahin karte.'],
            ],
        ],
        [
            'id' => 'contract',
            'heading' => 'Ek contract',
            'steps' => [
                'Bill it: register contract ke saath khulta hai. Paise abhi lein ya credit par chhorein.',
                'Unit aaye ya aap visit par jayein to Raise a job. Job card contract se jura hota hai.',
                'Job ka bill aam tarah banayein. Jo contract cover karta hai woh bill par muft hota hai; baqi charge hota hai.',
            ],
            'items' => [
                ['label' => 'Renew', 'text' => 'Usi unit aur sharton par naya contract, is ke khatam hone ke agle din se.'],
                ['label' => 'Cancel contract', 'text' => 'Sirf bill hone se pehle. Bill ho chuka contract us ka bill cancel karne se khatam hota hai, jo contract par jobs bill hone ke baad mana hai.'],
            ],
        ],
    ],
];
