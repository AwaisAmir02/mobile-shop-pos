<?php

// Guide: Projects. Labels match the screen exactly.

return [
    'title' => 'Projects',
    'summary' => 'Client work billed by milestone or by the hour.',
    'sections' => [
        [
            'id' => 'projects',
            'heading' => 'Projects',
            'items' => [
                [
                    'label' => 'New Project',
                    'text' => 'The client, the project and its milestones: what each one bills. With an hourly rate, milestones are optional. A quotation accepted as a project starts one too.',
                ],
                [
                    'label' => 'Open',
                    'text' => 'The project\'s page, where each milestone is billed when you reach it.',
                ],
                [
                    'label' => 'Received',
                    'text' => 'What the client has paid on the project\'s invoices, sales tax included. Amounts show to people with Sales access; the Projects permission alone shows the work without them.',
                ],
            ],
        ],
    ],
];
