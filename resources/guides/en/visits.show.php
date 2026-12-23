<?php

// Guide: Visit. Labels match the screen exactly.

return [
    'title' => 'Visit',
    'summary' => 'The doctor\'s record of one visit: vitals, notes, diagnosis, tests and prescription.',
    'sections' => [
        [
            'id' => 'write',
            'heading' => 'Writing the visit',
            'items' => [
                ['label' => 'Diagnosis', 'text' => 'In your words. Kept encrypted.'],
                ['label' => 'ICD-10 code', 'text' => 'Optional. Find a code by name, or type one such as J06.9.'],
                ['label' => 'Save', 'text' => 'Keeps a draft you can still change.'],
                ['label' => 'Sign', 'text' => 'Locks the record. After that it can\'t be changed, only amended.'],
            ],
        ],
        [
            'id' => 'after',
            'heading' => 'After signing',
            'items' => [
                ['label' => 'Amend', 'text' => 'A correction with its reason, kept beside the original. Both stay on the record.'],
                ['label' => 'Order', 'text' => 'Orders a test for this visit.'],
            ],
        ],
        [
            'id' => 'rx',
            'heading' => 'Prescription',
            'items' => [
                ['label' => 'How often', 'text' => 'Once, twice or three times a day, at bedtime, when needed, and more. Printed in English and Roman Urdu.'],
                ['label' => 'Quantity to give', 'text' => 'Worked out from the dose and days; change it if needed.'],
                ['label' => 'Sign', 'text' => 'Signs the prescription. Its medicines can\'t be changed afterwards: write a new one.'],
            ],
        ],
    ],
];
