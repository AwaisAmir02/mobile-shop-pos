<?php

// Guide (Roman Urdu): Blood request. Labels match the screen exactly.

return [
    'title' => 'Blood request',
    'summary' => 'Mareez ka group, cross-match, issue aur transfusion par nazar.',
    'sections' => [
        [
            'id' => 'issue',
            'heading' => 'Issue karna',
            'items' => [
                [
                    'label' => 'Cross-match',
                    'text' => 'Red cells ke liye pehle compatible cross-match zaroori hai; compatible unit isi mareez ke liye rakh diya jata hai.',
                ],
                [
                    'label' => 'Issue',
                    'text' => 'Kis ne unit liya yeh record hota hai aur issue slip print hoti hai.'
                        .' Emergency mein doctor cross-match se pehle red cells release kar sakta hai; slip par likha jata hai.',
                ],
                [
                    'label' => 'Came back',
                    'text' => '30 minute ke andar wapas aaya unit shelf par wapas jata hai; baad mein zaya hota hai. Uska charge cancel hota hai.',
                ],
                [
                    'label' => 'Reaction',
                    'text' => 'Transfusion reaction report karein: qisam, shiddat aur kya kiya gaya. Baad mein badla nahin ja sakta.',
                ],
            ],
        ],
    ],
];
