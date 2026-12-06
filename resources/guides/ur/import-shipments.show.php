<?php

// Guide (Roman Urdu): Shipment. Labels match the screen exactly.

return [
    'title' => 'Shipment',
    'summary' => 'Shipment track karein, us ka maal us par receive karein, aur land karne ka kharcha maal ki qeemat mein daalein.',
    'sections' => [
        [
            'id' => 'tracking',
            'heading' => 'Tracking',
            'items' => [
                [
                    'label' => 'LC number',
                    'text' => 'Letter of credit, us ka bank aur kholne ki tareekh.',
                ],
                [
                    'label' => 'Bill of lading',
                    'text' => 'Vessel, containers aur port ke saath. Tareekhein (shipped, expected, arrived, cleared) batati hain ke shipment kahan hai.',
                ],
                [
                    'label' => 'Spread charges by',
                    'text' => 'Maal ki value (duty ke liye aam) ya quantity (fi piece freight ke liye). Pehla charge lagne ke baad badal nahin sakta.',
                ],
            ],
        ],
        [
            'id' => 'charges',
            'heading' => 'Import charges',
            'items' => [
                [
                    'label' => 'Add Charge',
                    'text' => 'Jo diya aur kahan se diya (Cash & Balances mein aata hai), aur shipment ke har batch ki unit cost us ke hisse se barhata hai. Vendor ka baqaya nahin badalta.',
                ],
                [
                    'label' => 'Landed cost',
                    'text' => 'Har batch ki unit cost, khareed par aur land hone ke baad. Jo units bik chuke woh apni qeemat par rehte hain; un ka hissa Inventory Adjustments mein.',
                ],
                [
                    'label' => 'Cancel',
                    'text' => 'Charge wapas nikalta hai, sirf jab batches waise hi hon: tab se kuch bika, wapas hua ya naya charge na laga ho. Pehle baad wale charges.',
                ],
            ],
        ],
    ],
];
