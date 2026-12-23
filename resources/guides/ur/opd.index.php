<?php

// Guide (Roman Urdu): OPD. Labels match the screen exactly.

return [
    'title' => 'OPD',
    'summary' => 'Har doctor ka din: booking aur walk-in tokens ek hi board par.',
    'sections' => [
        [
            'id' => 'book',
            'heading' => 'Booking',
            'items' => [
                ['label' => 'Book / Token', 'text' => 'Mareez aur doctor chunein. Waqt ke saath booking; baghair waqt agla walk-in token.'],
                ['label' => 'Slip', 'text' => 'Mareez ke liye token slip print karta hai.'],
                ['label' => 'Link patient', 'text' => 'Online booking ka abhi mareez nahin hota: aane par jor dein.'],
            ],
        ],
        [
            'id' => 'day',
            'heading' => 'Din bhar',
            'items' => [
                ['label' => 'Arrived', 'text' => 'Booking ko intezar ki line mein le aata hai.'],
                ['label' => 'Bill', 'text' => 'Consultation fee, procedures aur tests ek bill par, payer ke account par.'],
                ['label' => 'No-show', 'text' => 'Mareez nahin aaya.'],
            ],
        ],
    ],
];
