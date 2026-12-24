<?php

// Guide: Maintenance Contracts. Labels match the screen exactly.

return [
    'title' => 'Maintenance Contracts',
    'summary' => 'Annual maintenance contracts (AMC): a customer pays upfront and their unit\'s visits are covered for the period.',
    'sections' => [
        [
            'id' => 'list',
            'heading' => 'Contracts',
            'intro' => 'Search by customer, unit, serial or AMC number.',
            'items' => [
                ['label' => 'Running', 'text' => 'Billed contracts that have not ended.'],
                ['label' => 'Ending in 30 days', 'text' => 'Contracts to offer a renewal on.'],
                ['label' => 'Not billed', 'text' => 'Created but not billed yet. They cover nothing until billed.'],
            ],
        ],
        [
            'id' => 'contract',
            'heading' => 'One contract',
            'steps' => [
                'Bill it: the register opens with the contract on the bill. Take the money now or leave it on credit.',
                'Raise a job when the unit comes in or you visit. The job card is linked to the contract.',
                'Bill the job as usual. What the contract covers is on the bill at nothing; anything else is charged.',
            ],
            'items' => [
                ['label' => 'Renew', 'text' => 'A new contract for the same unit and terms, starting the day after this one ends.'],
                ['label' => 'Cancel contract', 'text' => 'Only before it is billed. A billed contract ends by cancelling its bill, which is refused once jobs were billed under it.'],
            ],
        ],
    ],
];
