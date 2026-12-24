<?php

// Guide (Roman Urdu): new / edit maintenance contract. Labels match the screen exactly.

return [
    'title' => 'Maintenance contract',
    'summary' => 'Customer, un ka unit, muddat, kitne visits aur contract kya cover karta hai.',
    'sections' => [
        [
            'id' => 'form',
            'heading' => 'Bharna',
            'items' => [
                ['label' => 'Visits included', 'text' => 'Kitni jobs ke paise is mein hain. Job bill hone par ginti hoti hai. Jitni zaroorat ho, us ke liye khali chhorein.'],
                ['label' => 'It covers', 'text' => 'Labour, site visit charge aur parts. Contract wali job par yeh muft bill hote hain; jo tick nahin woh aam tarah charge hota hai.'],
                ['label' => 'Price (Rs)', 'text' => 'Contract ki qeemat, poori us ke bill par. Bill hone ke baad badal nahin sakti.'],
            ],
        ],
    ],
];
