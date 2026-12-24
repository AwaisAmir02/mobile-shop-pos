<?php

// Guide: new / edit maintenance contract. Labels match the screen exactly.

return [
    'title' => 'Maintenance contract',
    'summary' => 'The customer, their unit, the period, how many visits and what the contract covers.',
    'sections' => [
        [
            'id' => 'form',
            'heading' => 'Filling it in',
            'items' => [
                ['label' => 'Visits included', 'text' => 'How many jobs it pays for. A job counts once it is billed. Leave blank for as many as needed.'],
                ['label' => 'It covers', 'text' => 'Labour, the site visit charge and parts. On a job under the contract these are billed at nothing; anything not ticked is charged as usual.'],
                ['label' => 'Price (Rs)', 'text' => 'What the customer pays for the contract, all on its bill. It can\'t change once billed.'],
            ],
        ],
    ],
];
