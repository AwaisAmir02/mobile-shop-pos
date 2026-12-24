<?php

// Guide (Roman Urdu): Blood bank stock. Labels match the screen exactly.

return [
    'title' => 'Blood bank stock',
    'summary' => 'Shelf par units, group aur component ke hisaab se, expiry ke saath.',
    'sections' => [
        [
            'id' => 'stock',
            'heading' => 'Stock',
            'items' => [
                [
                    'label' => 'Receive units',
                    'text' => 'Doosre blood bank ya regional centre se aaye screened units: seedha shelf par jaate hain.',
                ],
                [
                    'label' => 'Throw away expired',
                    'text' => 'Expiry guzar chuke sab units ek saath zaya karta hai.',
                ],
                [
                    'label' => 'Throw away',
                    'text' => 'Kharab ya fail unit, wajah ke saath. Kuch delete nahin hota: unit discarded ke taur par record mein rehta hai.',
                ],
            ],
        ],
    ],
];
