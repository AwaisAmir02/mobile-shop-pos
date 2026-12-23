<?php

// Guide: Health Report. Labels match the screen exactly.

return [
    'title' => 'Health Report',
    'summary' => 'Takings from visits and admissions, from the bills, by department and by doctor.',
    'sections' => [
        [
            'id' => 'report',
            'heading' => 'The report',
            'items' => [
                ['label' => 'OPD', 'text' => 'Bills of visits, by the doctor\'s department.'],
                ['label' => 'IPD', 'text' => 'Bills of admissions, by the admission\'s department.'],
            ],
        ],
    ],
];
