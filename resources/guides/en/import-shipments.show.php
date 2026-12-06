<?php

// Guide: Shipment. Labels match the screen exactly.

return [
    'title' => 'Shipment',
    'summary' => 'Track the shipment, receive its goods against it, and spread what it cost to land them into their cost.',
    'sections' => [
        [
            'id' => 'tracking',
            'heading' => 'Tracking',
            'items' => [
                [
                    'label' => 'LC number',
                    'text' => 'The letter of credit, its bank and the day it was opened.',
                ],
                [
                    'label' => 'Bill of lading',
                    'text' => 'With the vessel, containers and port. The dates (shipped, expected, arrived, cleared) say where it is.',
                ],
                [
                    'label' => 'Spread charges by',
                    'text' => 'Value of the goods (usual for duty) or quantity (for freight by the piece). It is fixed once a charge is spread.',
                ],
            ],
        ],
        [
            'id' => 'charges',
            'heading' => 'Import charges',
            'items' => [
                [
                    'label' => 'Add Charge',
                    'text' => 'Records what was paid and where from (it joins Cash & Balances), and raises the unit cost of each batch on the shipment by its share. What the vendor is owed does not change.',
                ],
                [
                    'label' => 'Landed cost',
                    'text' => 'Each batch\'s unit cost as bought and as landed. Units already sold keep the cost they were sold at; their share goes to Inventory Adjustments.',
                ],
                [
                    'label' => 'Cancel',
                    'text' => 'Takes a charge back out, only while its batches are as it left them: nothing sold, returned or charged since. The later charges first.',
                ],
            ],
        ],
    ],
];
