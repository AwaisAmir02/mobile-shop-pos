<?php

// Guide: Blood bank stock. Labels match the screen exactly.

return [
    'title' => 'Blood bank stock',
    'summary' => 'Units on the shelf by group and component, with their expiry.',
    'sections' => [
        [
            'id' => 'stock',
            'heading' => 'Stock',
            'items' => [
                [
                    'label' => 'Receive units',
                    'text' => 'Units from another blood bank or the regional centre, already screened: they go straight onto the shelf.',
                ],
                [
                    'label' => 'Throw away expired',
                    'text' => 'Throws away every unit past its expiry date in one go.',
                ],
                [
                    'label' => 'Throw away',
                    'text' => 'A damaged or failed unit, with the reason. Nothing is deleted: the unit stays on record as discarded.',
                ],
            ],
        ],
    ],
];
