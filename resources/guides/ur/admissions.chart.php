<?php

// Guide (Roman Urdu): Chart. Labels match the screen exactly.

return [
    'title' => 'Chart',
    'summary' => 'Ek admission ki dawaiyan, vitals aur notes, jaise jaise hon.',
    'sections' => [
        [
            'id' => 'medicines',
            'heading' => 'Dawaiyan',
            'items' => [
                [
                    'label' => 'New order',
                    'text' => 'Doctor ka order: dawa, dose, tareeqa, kitni baar aur kitne din. Order dene wale doctor ka naam chunein.',
                ],
                [
                    'label' => 'Due',
                    'text' => 'Abhi ki dose. Bed par tap karke likhein: di, roki, mana ki ya reh gayi.',
                ],
                [
                    'label' => 'Overdue',
                    'text' => 'Ek ghante se zyada pehle ki dose jo abhi tak likhi nahin gayi.',
                ],
                [
                    'label' => 'Stop',
                    'text' => 'Order band karta hai. Dose ya waqt badalna ho to band karke naya order likhein.',
                ],
                [
                    'label' => 'Give a dose',
                    'text' => 'Zaroorat ke waqt (SOS) wale order ki dose, jab bhi di jaye.',
                ],
            ],
        ],
        [
            'id' => 'vitals',
            'heading' => 'Vitals',
            'items' => [
                [
                    'label' => 'Add vitals',
                    'text' => 'BP, pulse, bukhar, saans, oxygen, sugar aur dard, jis waqt liye gaye.',
                ],
                [
                    'label' => 'ICU readings',
                    'text' => 'GCS, saans ki madad, FiO2, PEEP, CVP aur andar bahar ke fluids, din ke balance ke saath. ICU ward mein hamesha.',
                ],
            ],
        ],
        [
            'id' => 'notes',
            'heading' => 'Notes',
            'items' => [
                [
                    'label' => 'Add note',
                    'text' => 'Doctor ka progress note ya nursing note, tareekh ke saath. Encrypted rehta hai.',
                ],
                [
                    'label' => 'Strike out',
                    'text' => 'Ghalat entry chart par kati hui rehti hai, aap ki wajah ke saath. Sahi entry dobara karein.',
                ],
            ],
        ],
        [
            'id' => 'registers',
            'heading' => 'Register',
            'items' => [
                [
                    'label' => 'Request blood',
                    'text' => 'Is mareez ke liye khoon ki request kholta hai, isi admission se juri hui.',
                    'tool' => 'blood_bank',
                ],
                [
                    'label' => 'Raise MLC',
                    'text' => 'Case ko police ke liye medico-legal register par daalta hai.',
                    'tool' => 'emergency',
                ],
                [
                    'label' => 'Record a birth',
                    'text' => 'Har bachay ki ek line birth register par, print ke liye birth slip ke saath.',
                    'tool' => 'births_deaths',
                ],
                [
                    'label' => 'Record the death',
                    'text' => 'Maut ko register par daalta hai, certificate print ke liye.',
                    'tool' => 'births_deaths',
                ],
            ],
        ],
    ],
];
