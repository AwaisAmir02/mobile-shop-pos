<?php

// Guide (Roman Urdu): Visit. Labels match the screen exactly.

return [
    'title' => 'Visit',
    'summary' => 'Ek visit ka doctor ka record: vitals, notes, tashkhees, tests aur nuskha.',
    'sections' => [
        [
            'id' => 'write',
            'heading' => 'Visit likhna',
            'items' => [
                ['label' => 'Diagnosis', 'text' => 'Apne alfaaz mein. Encrypt kar ke rakhi jaati hai.'],
                ['label' => 'ICD-10 code', 'text' => 'Ikhtiyari. Naam se code dhoondein, ya J06.9 jaisa likhein.'],
                ['label' => 'Save', 'text' => 'Draft mehfooz, abhi badal sakte hain.'],
                ['label' => 'Sign', 'text' => 'Record lock ho jaata hai. Phir badla nahin ja sakta, sirf amend.'],
            ],
        ],
        [
            'id' => 'after',
            'heading' => 'Sign ke baad',
            'items' => [
                ['label' => 'Amend', 'text' => 'Wajah ke saath durusti, asal ke saath rakhi jaati hai. Dono record par rehte hain.'],
                ['label' => 'Order', 'text' => 'Is visit ke liye test order karta hai.'],
            ],
        ],
        [
            'id' => 'rx',
            'heading' => 'Nuskha',
            'items' => [
                ['label' => 'How often', 'text' => 'Din mein ek, do ya teen baar, sotay waqt, zaroorat ke waqt, waghaira. English aur Roman Urdu mein print.'],
                ['label' => 'Quantity to give', 'text' => 'Dose aur dinon se hisaab; zaroorat ho to badlein.'],
                ['label' => 'Sign', 'text' => 'Nuskha sign. Phir dawaiyan nahin badal saktein: naya likhein.'],
            ],
        ],
    ],
];
