<?php

// Guide (Roman Urdu): Quotations. Labels match the screen exactly.

return [
    'title' => 'Quotations',
    'summary' => 'Customer ke liye products aur kaam ki qeemat lagayein, print karein, aur maan jayein to bill banayein.',
    'sections' => [
        [
            'id' => 'quote',
            'heading' => 'Quotation banana',
            'items' => [
                [
                    'label' => 'New Quotation',
                    'text' => 'Stock se product chunein, ya product khali chhor kar line likh dein (service, transport). Payment se pehle bhejne ke liye Proforma invoice chunein.',
                ],
                [
                    'label' => 'PDF',
                    'text' => 'Aap ka aur customer ka NTN aur STRN, aur aaj ke rate par aap ka sales tax ke saath print hota hai.',
                ],
            ],
        ],
        [
            'id' => 'decide',
            'heading' => 'Jab customer faisla kare',
            'items' => [
                [
                    'label' => 'Accept',
                    'text' => 'Quote ki qeemat par sale (sales tax ke saath), baad mein deliver hone wala sales order, ya milestone par bill hone wala project bana deta hai.',
                ],
                [
                    'label' => 'Declined',
                    'text' => 'Customer ne inkaar kiya. Record ke liye list mein rehta hai.',
                ],
            ],
        ],
    ],
];
