<?php

// Guide: Panel Claims. Labels match the screen exactly.

return [
    'title' => 'Panel Claims',
    'summary' => 'What each panel company or insurer owes you, claim by claim. Claims are tracked here and sent to the insurer as you do today.',
    'sections' => [
        [
            'id' => 'claims',
            'heading' => 'Claims',
            'items' => [
                ['label' => 'New claim', 'text' => 'The patient, the panel, the amount and the member or card number.'],
                ['label' => 'Papers ready', 'text' => 'Tick the documents that went with the claim.'],
                ['label' => 'Status', 'text' => 'Move it along as the insurer answers. The payment itself is taken in on the payer\'s account.'],
            ],
        ],
    ],
];
