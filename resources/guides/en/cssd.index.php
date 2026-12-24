<?php

// Guide: CSSD. Labels match the screen exactly.

return [
    'title' => 'CSSD',
    'summary' => 'What was sterilized, by whom and when, and where each pack went.',
    'sections' => [
        [
            'id' => 'cssd',
            'heading' => 'Sterile supply',
            'items' => [
                [
                    'label' => 'Add a set',
                    'text' => 'Each instrument set once: its tag code, contents and how many days a pack stays sterile.',
                ],
                [
                    'label' => 'Record a load',
                    'text' => 'The sterilizer run: method, machine, time and the sets in it.',
                ],
                [
                    'label' => 'Check',
                    'text' => 'Read the load\'s indicators. A passed load\'s packs go on the shelf; a failed one\'s never go out.',
                ],
                [
                    'label' => 'Send',
                    'text' => 'Sends a pack to one ward, theatre or other place.',
                ],
                [
                    'label' => 'Came back',
                    'text' => 'The pack is back: the set can go through its next load.',
                ],
            ],
        ],
    ],
];
