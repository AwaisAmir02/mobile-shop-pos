<?php

// Guide: MLC register. Labels match the screen exactly.

return [
    'title' => 'MLC register',
    'summary' => 'Medico-legal cases for the police, a month at a time.',
    'sections' => [
        [
            'id' => 'cases',
            'heading' => 'Cases',
            'items' => [
                [
                    'label' => 'Open',
                    'text' => 'Fill in the police station, the officer and the docket number when they come. Changing what was written needs a reason, and the earlier value is kept.',
                ],
                [
                    'label' => 'Not yet told',
                    'text' => 'The police haven\'t been informed yet.',
                ],
                [
                    'label' => 'Print',
                    'text' => 'The MLC report for the police, with the injuries as written.',
                ],
            ],
        ],
    ],
];
