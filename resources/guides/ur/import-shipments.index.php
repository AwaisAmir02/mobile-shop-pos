<?php

// Guide (Roman Urdu): Shipments. Labels match the screen exactly.

return [
    'title' => 'Shipments',
    'summary' => 'Aap ka import jo raste mein hai, LC se clearance tak, aur har shipment ko land karne ka kharcha.',
    'sections' => [
        [
            'id' => 'list',
            'heading' => 'List',
            'items' => [
                [
                    'label' => 'On the way',
                    'text' => 'Woh shipments jo abhi clear nahin hui. Clear hone wali doosre tab mein.',
                ],
                [
                    'label' => 'Where it is',
                    'text' => 'Tareekhon se aakhri marhala: LC khula, raste mein, pohanch gayi, clear.',
                ],
                [
                    'label' => 'Import charges',
                    'text' => 'Duty, clearing, freight waghera jo is par diye gaye, aane wale maal ki qeemat mein taqseem.',
                ],
                [
                    'label' => 'Purchase Orders',
                    'text' => 'Shipment apne purchase order se Add Shipment ke zariye banti hai.',
                ],
            ],
        ],
    ],
];
