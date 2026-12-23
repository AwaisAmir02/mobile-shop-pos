<?php

// Guide (Roman Urdu): Patients. Labels match the screen exactly.

return [
    'title' => 'Patients',
    'summary' => 'Mareez ko ek dafa register karein aur MR number, naam, phone ya CNIC se dobara dhoondein. Har mareez ka ek payer hota hai: jis account par bill jaate hain.',
    'sections' => [
        [
            'id' => 'register',
            'heading' => 'Register karna',
            'items' => [
                ['label' => 'Register Patient', 'text' => 'Form kholta hai. Mareez ko agla MR number milta hai.'],
                ['label' => 'Who pays', 'text' => 'Mareez khud, pehle se mojood ghar ka fard ya employer, ya koi naya.'],
                ['label' => 'The patient is the payer\'s', 'text' => 'Rishta, jaise Son ya Wife. Bachcha aam tor par walid ke account par hota hai.'],
                ['label' => 'Patient\'s own mobile', 'text' => 'Baalig mareez ka apna number. Online code yahin aata hai, payer ko kabhi nahin.'],
                ['label' => 'Allergies', 'text' => 'Har visit ke upar laal rang mein dikhti hain. Encrypt kar ke rakhi jaati hain.'],
            ],
        ],
        [
            'id' => 'find',
            'heading' => 'Dhoondna',
            'items' => [
                ['label' => 'Search patients', 'text' => 'MR number, naam, phone ya poora CNIC.'],
            ],
        ],
    ],
];
