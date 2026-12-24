<?php

// Guide (Roman Urdu): Emergency. Labels match the screen exactly.

return [
    'title' => 'Emergency',
    'summary' => 'ER mein kaun aaya, kitni jaldi dekhna hai, aur phir kya hua.',
    'sections' => [
        [
            'id' => 'arrivals',
            'heading' => 'Aamad',
            'items' => [
                [
                    'label' => 'Log arrival',
                    'text' => 'Kaun, kab aur kaise aaya. Register nahin? Naam likh kar register karein.',
                ],
                [
                    'label' => 'Set triage',
                    'text' => 'Rang, laal pehle. Apne rang ke waqt se zyada intezar karne wala nishaan zada hota hai.',
                    'needs' => 'health-clinical',
                ],
                [
                    'label' => 'Take patient',
                    'text' => 'ER doctor mareez ko leta hai.',
                    'needs' => 'health-clinical',
                ],
                [
                    'label' => 'Admit',
                    'text' => 'Bed board kholta hai. Bed milte hi ER register admitted ho jata hai.',
                ],
                [
                    'label' => 'Close',
                    'text' => 'Ghar bheja, refer kiya, mashwaray ke khilaf gaya, ya inteqal hua.',
                    'needs' => 'health-clinical',
                ],
                [
                    'label' => 'MLC',
                    'text' => 'Case ko medico-legal register par daalta hai.',
                    'needs' => 'health-clinical',
                ],
                [
                    'label' => 'Bill',
                    'text' => 'ER visit ka bill Health Setup ki ER fee (ya doctor ki fee) par. Admit mareez ka bill unke running bill par jata hai.',
                    'needs' => 'health-desk',
                ],
                [
                    'label' => 'Record',
                    'text' => 'Visit kholta hai: notes, nuskha ya tests, OPD ki tarah.',
                    'needs' => 'health-clinical',
                ],
            ],
        ],
    ],
];
