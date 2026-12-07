<?php

// Guide: New Transfer (and changing a draft). Labels match the screen exactly.

return [
    'title' => 'New Transfer',
    'summary' => 'What to send, from which branch to which. Only stock the sending branch has can be added.',
    'sections' => [
        [
            'id' => 'items',
            'heading' => 'Making it',
            'items' => [
                ['label' => 'Find product', 'text' => 'Search by name or barcode. Only products the sending branch has in stock show, with how much it has.'],
                ['label' => 'From', 'text' => 'The branch the stock leaves. Staff kept to one branch always send from their own.'],
                ['label' => 'To', 'text' => 'The branch that receives it.'],
                ['label' => 'Send Now', 'text' => 'Saves and sends at once: the stock leaves the sending branch now.'],
                ['label' => 'Save as Draft', 'text' => 'Saves it without moving anything, to send later.'],
            ],
        ],
    ],
];
