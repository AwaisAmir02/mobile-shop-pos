<?php

// Guide (Roman Urdu): one customer's page. Labels stay in English, exactly as on screen.

return [
    'title' => 'Customer page',
    'summary' => 'Ek customer: total kitna baqi hai, kahan se baqi hai, aur unki saari sales.',
    'sections' => [
        [
            'id' => 'figures',
            'heading' => 'Upar wali figures',
            'items' => [
                ['label' => 'Total Owed', 'text' => 'Unhon ne kul kitna dena hai: udhaar loans aur unpaid sales aur services mila kar. Wahi raqam jo Udhaar list par hai.'],
                ['label' => 'Sales Outstanding', 'text' => 'Unki sales ka baqi hissa.'],
                ['label' => 'Udhaar Loans', 'text' => 'Udhaar ke taur par diye ya liye gaye paise, sales se alag.'],
                ['label' => 'Total Sales', 'text' => 'Unhon ne kul kitna khareeda, aur kitni sales mein.'],
            ],
        ],
        [
            'id' => 'below',
            'heading' => 'Neeche',
            'items' => [
                ['label' => 'Sales History', 'text' => 'Is customer ki har sale. Kisi par tap karein, receipt khul jayegi.'],
                ['label' => 'Progress', 'text' => 'Gym aur trainer ke liye: har check par wazan, body fat aur naap darj karein. Chart mein waqt ke saath wazan, aur dabbon mein pehli reading se ab tak ka farq.', 'tool' => 'progress'],
                ['label' => 'Workout Plan', 'text' => 'Unki routine aur diet likhein. Naya plan banane se purane Show other plans mein rehte hain. Send on WhatsApp plan likha hua chat khol deta hai.', 'tool' => 'progress'],
                ['label' => 'Client Portal', 'text' => 'Agency ke liye: is client ke kisi shakhs ko login dein. Woh apne projects, files aur invoices dekhta hai, aur kaam approve karta ya tabdeeli maangta hai. Login kabhi bhi band kar sakte hain.', 'needs' => 'sales'],
                ['label' => 'Courier Terms', 'text' => 'Courier ke liye: yeh shipper kaise bill hota hai, rate card aur pickup address. Receivers confirm with a code receiver ke phone par code bhejta hai (WhatsApp, ya SMS jahan on ho). The code is proof enough tick karein to rider ko photo nahin leni.', 'tool' => 'parcels'],
                ['label' => 'Open their Udhaar', 'text' => 'Unka udhaar page: udhaar ya wapsi darj karein, ya kisi unpaid sale ki payment lein.', 'needs' => 'udhaar'],
            ],
        ],
    ],
];
