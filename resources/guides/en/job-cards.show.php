<?php

// Guide: Job Card. Labels match the screen exactly.

return [
    'title' => 'Job Card',
    'summary' => 'One job: its status, parts and labour, the customer\'s OK, advance, and billing.',
    'sections' => [
        [
            'id' => 'estimate',
            'heading' => 'Parts & labour',
            'intro' => 'Parts come from stock when the job is billed.',
            'items' => [
                [
                    'label' => 'Customer approved',
                    'text' => 'Records the customer\'s OK on the estimate.',
                ],
                [
                    'label' => 'Ready',
                    'text' => 'Tells the customer on WhatsApp, or gives you a button to.',
                ],
                [
                    'label' => 'Bill & deliver',
                    'text' => 'Opens New Sale with the parts and labour; the warranty starts then.',
                ],
                [
                    'label' => 'Inspection checklist',
                    'text' => 'Start from a ready-made list (AC service, vehicle check) or one you saved, then mark each item OK, Fault or N/A. It prints on the job card PDF.',
                ],
                [
                    'label' => 'Photos',
                    'text' => 'Before, after and damage photos, kept private with the job. Take them as the unit comes in so its condition is on record.',
                ],
            ],
        ],
    ],
];
