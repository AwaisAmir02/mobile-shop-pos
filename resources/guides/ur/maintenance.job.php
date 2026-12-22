<?php

// Guide (Roman Urdu): Maintenance Job. Labels match the screen exactly.

return [
    'title' => 'Maintenance Job',
    'summary' => 'Ek job: machine kitne din band rahi, kaun se spare parts lage, aur use mukammal ya cancel karna.',
    'sections' => [
        [
            'id' => 'job',
            'heading' => 'Job',
            'items' => [
                [
                    'label' => 'Down from',
                    'text' => 'Pehla din jab machine nahi chal saki. Yeh din capacity board par band dikhte hain aur wahan kuch plan nahi hota.',
                ],
                [
                    'label' => 'Back on',
                    'text' => 'Jis din machine phir chali. Band hone tak khali chhorein; job done karne par done ka din bhar jata hai.',
                ],
            ],
        ],
        [
            'id' => 'parts',
            'heading' => 'Spare parts',
            'items' => [
                [
                    'label' => 'Take from stock',
                    'text' => 'Part apne batches se stock se nikalta hai jaise material issue hota hai, aur apni cost par Repairs & Maintenance kharche ke taur par post hota hai. Koi cash nahi jata: kharidte waqt de diya gaya tha.',
                ],
                [
                    'label' => 'Put back',
                    'text' => 'Part ko usi batch mein wapas karta hai aur us ka kharcha cancel karta hai. Parts sirf yahan badle ja sakte hain, Expenses mein nahi.',
                ],
            ],
        ],
        [
            'id' => 'finish',
            'heading' => 'Mukammal karna',
            'items' => [
                [
                    'label' => 'Mark as done',
                    'text' => 'Job band karta hai. Planned job ka schedule done ke din se phir ginna shuru karta hai.',
                ],
                [
                    'label' => 'Cancel job',
                    'text' => 'Har part stock mein wapas aur us ka kharcha cancel; machine ab band nahi gini jati.',
                ],
            ],
        ],
    ],
];
