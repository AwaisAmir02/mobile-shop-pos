<?php

// Guide: Emergency. Labels match the screen exactly.

return [
    'title' => 'Emergency',
    'summary' => 'Who came into the ER, how urgent they are, and what happened next.',
    'sections' => [
        [
            'id' => 'arrivals',
            'heading' => 'Arrivals',
            'items' => [
                [
                    'label' => 'Log arrival',
                    'text' => 'Who came, when and how. Not registered yet? Fill in a name to register them.',
                ],
                [
                    'label' => 'Set triage',
                    'text' => 'The colour, red first. A patient waiting past their colour\'s time is flagged.',
                    'needs' => 'health-clinical',
                ],
                [
                    'label' => 'Take patient',
                    'text' => 'The ER doctor takes them.',
                    'needs' => 'health-clinical',
                ],
                [
                    'label' => 'Admit',
                    'text' => 'Opens the bed board. When they get a bed, the ER register closes as admitted.',
                ],
                [
                    'label' => 'Close',
                    'text' => 'Sent home, referred, left against advice, or died.',
                    'needs' => 'health-clinical',
                ],
                [
                    'label' => 'MLC',
                    'text' => 'Puts the case on the medico-legal register.',
                    'needs' => 'health-clinical',
                ],
                [
                    'label' => 'Bill',
                    'text' => 'Bills the ER visit at the ER fee from Health Setup (or the doctor\'s fee). An admitted patient\'s goes on their running bill.',
                    'needs' => 'health-desk',
                ],
                [
                    'label' => 'Record',
                    'text' => 'Opens the visit to write notes, a prescription or tests, as in OPD.',
                    'needs' => 'health-clinical',
                ],
            ],
        ],
    ],
];
